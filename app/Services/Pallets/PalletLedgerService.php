<?php

namespace App\Services\Pallets;

use App\Models\PalletMonthClose;
use App\Models\PalletMovement;
use App\Models\PalletMovementType;
use App\Models\User;
use App\Services\Pallets\Exceptions\PalletBalanceNegative;
use App\Services\Pallets\Exceptions\PalletBeforeOpening;
use App\Services\Pallets\Exceptions\PalletDocumentInvalid;
use App\Services\Pallets\Exceptions\PalletDocumentTaken;
use App\Services\Pallets\Exceptions\PalletEntryInvalid;
use App\Services\Pallets\Exceptions\PalletMonthClosed;
use App\Services\Pallets\Exceptions\PalletMonthCloseRefused;
use App\Services\Pallets\Exceptions\PalletOpeningExists;
use App\Services\Pallets\Exceptions\PalletOpeningInUse;
use App\Services\Pallets\Exceptions\PalletOpeningMissing;
use App\Services\Pallets\Exceptions\PalletOpeningTooLate;
use App\Services\Stock\Exceptions\NotAllowed;
use App\Support\Audit;
use App\Support\CompanyTime;
use App\Support\Format;
use App\Support\Ids;
use App\Support\Pallets\PalletDocuments;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovementTypes;
use App\Support\Pallets\PalletScope;
use App\Support\StorageStatuses;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes the daily tracker: movements (pallets in / out of one warehouse for
 * one customer and storage status, linking their operation), each scope's
 * Opening, adjustments after a count, and month close. Every change happens
 * here, inside one transaction with the scope locked, and ends by rebuilding
 * the scope's daily balance (fn_pallet_recalc) from the earliest day touched,
 * so a back-dated change updates every later day and month.
 *
 * Every rule is checked here first with its own translated message; the
 * database checks them again (trg_validate_pallet_movement,
 * trg_pallet_period_lock, fn_pallet_recalc) and its refusals are translated
 * into the same exceptions. Only pallets make the balance; boxes, pieces,
 * CBM, wrapping, handled-only pallets and overtime are recorded and totalled.
 */
final class PalletLedgerService
{
    /** Highest quantity in one field, as on operation lines. */
    public const MAX_QTY = 999_999;

    public const REMARKS_MAX = 255;

    public const REASON_MAX = 255;

    /** Reasons a user picks for an adjustment (pallet_movement.reason_code). */
    public const REASONS = ['STOCK_COUNT_VARIANCE', 'LOSS_THEFT', 'DATA_ENTRY_CORRECTION', 'OTHER'];

    /** The reason of the adjustments the Excel import makes when a month's opening differs. */
    public const IMPORT_REASON = 'IMPORT_RECONCILE';

    /**
     * Adds a movement that links an operation (Receipt, Delivery note,
     * Transfer In / Out). The same form submitted twice (same request id)
     * returns the movement the first one saved.
     */
    public function record(PalletMovementInput $input, User $by): PalletMovement
    {
        $this->allow($by, 'pallet.create', 'tracker.errors.cannot_create');

        if ($input->requestId !== null && ($existing = $this->byRequest($input->requestId)) !== null) {
            return $existing;
        }

        $type = $this->linkingType($input->type);
        $values = $this->checkMovement($input, $type, $by);
        $scope = new PalletScope($input->warehouseId, $input->customerId, $input->storageStatus);

        return $this->writeMovement(function () use ($input, $type, $values, $scope, $by) {
            $this->lock($scope);
            $this->checkAfterOpening($scope, $input->date);
            $other = $this->checkDocuments($input, $type);
            $this->checkAvailable($type, $scope, $input->date, $values['pallets']);

            $id = (string) DB::table('pallet_movement')->insertGetId($values + [
                'other_warehouse_id' => $other,
                'client_request_id' => $input->requestId,
                'created_by' => $by->id,
            ], 'id');
            $this->link($id, $input->operations());

            $this->recalc($scope, $input->date);
            Audit::record('pallet_movement', $id, 'CREATE', null, $this->snapshot($id), $by->id);

            return $this->fresh($id);
        }, $input->requestId);
    }

    /**
     * Changes a movement that links an operation, while its month (and the
     * new date's month) is open. An Opening is never changed (corrections are
     * adjustments) and an adjustment is deleted and counted again instead.
     */
    public function update(PalletMovement $movement, PalletMovementInput $input, User $by): PalletMovement
    {
        $this->allow($by, 'pallet.edit', 'tracker.errors.cannot_edit');
        $this->checkEditable($movement, $by);

        if (! $movement->type()->linksDocument()) {
            throw new PalletEntryInvalid('tracker.errors.not_editable', field: 'type');
        }

        $type = $this->linkingType($input->type);
        $values = $this->checkMovement($input, $type, $by);
        $old = $movement->scope();
        $new = new PalletScope($input->warehouseId, $input->customerId, $input->storageStatus);

        return $this->write(function () use ($movement, $input, $type, $values, $old, $new, $by) {
            $this->lock($old, $new);
            $current = $this->lockRow($movement);
            $before = $this->snapshot((string) $movement->id);

            $this->checkAfterOpening($new, $input->date);
            $other = $this->checkDocuments($input, $type, (string) $movement->id);
            $this->checkAvailable($type, $new, $input->date, $values['pallets'], $current);

            // Its operations go first: the old ones may not fit the new header.
            DB::table('pallet_movement_operation')->where('movement_id', $movement->id)->delete();
            DB::table('pallet_movement')->where('id', $movement->id)->update($values + [
                'other_warehouse_id' => $other,
                'updated_by' => $by->id,
                'updated_at' => CompanyTime::now(),
            ]);
            $this->link((string) $movement->id, $input->operations());

            // Calendar days, not instants: a date typed in the company time zone and one read back from the database.
            $from = CarbonImmutable::parse(min($current->movement_date->toDateString(), $input->date->toDateString()));

            if ($old->equals($new)) {
                $this->recalc($new, $from);
            } else {
                $this->recalc($old, $current->movement_date);
                $this->recalc($new, $input->date);
            }

            Audit::record('pallet_movement', (string) $movement->id, 'UPDATE', $before, $this->snapshot((string) $movement->id), $by->id);

            return $this->fresh((string) $movement->id);
        });
    }

    /**
     * Deletes a movement (kept, marked deleted, with the reason) while its
     * month is open. Refused when a later day would go below 0, and for an
     * Opening while other movements stand on it.
     */
    public function delete(PalletMovement $movement, string $reason, User $by): void
    {
        $this->allow($by, 'pallet.delete', 'tracker.errors.cannot_delete');
        $this->checkEditable($movement, $by);
        $reason = $this->reason($reason);

        $this->write(function () use ($movement, $reason, $by) {
            $scope = $movement->scope();
            $this->lock($scope);
            $current = $this->lockRow($movement);
            $before = $this->snapshot((string) $movement->id);

            if ($current->type()->is_opening && PalletMovement::query()->withoutGlobalScopes()->active()
                ->where($scope->where())->where('id', '<>', $movement->id)->exists()) {
                throw new PalletOpeningInUse('tracker.errors.opening_in_use');
            }

            DB::table('pallet_movement')->where('id', $movement->id)->update([
                'deleted_at' => CompanyTime::now(),
                'deleted_by' => $by->id,
                'delete_reason' => $reason,
            ]);

            $this->recalc($scope, $current->movement_date);
            Audit::record('pallet_movement', (string) $movement->id, 'DELETE', $before, $this->snapshot((string) $movement->id) + ['reason' => $reason], $by->id);
        });
    }

    /**
     * Sets a scope's Opening: its pallets on its first day (0 for a new
     * customer). Once per scope, on or before its first movement; every later
     * month opens on the previous closing. Corrections are adjustments.
     */
    public function setOpening(PalletScope $scope, CarbonImmutable $date, string $pallets, User $by, ?string $requestId = null, string $source = PalletMovement::MANUAL, ?string $importJobId = null): PalletMovement
    {
        $this->allow($by, $source === PalletMovement::IMPORT ? 'pallet.import' : 'pallet.opening', 'tracker.errors.cannot_set_opening');

        if ($requestId !== null && ($existing = $this->byRequest($requestId)) !== null) {
            return $existing;
        }

        $this->checkScope($scope, $by);
        $this->checkDate($scope, $date);
        $quantity = $this->quantity($pallets, 'pallets');
        $type = PalletMovementTypes::opening();

        return $this->writeMovement(function () use ($scope, $date, $quantity, $type, $by, $requestId, $source, $importJobId) {
            $this->lock($scope);

            if (PalletLedger::opening($scope) !== null) {
                throw new PalletOpeningExists('tracker.errors.opening_exists', $this->scopeParams($scope), field: 'pallets');
            }

            $first = PalletMovement::query()->withoutGlobalScopes()->active()->where($scope->where())->min('movement_date');

            if ($first !== null && substr((string) $first, 0, 10) < $date->toDateString()) {
                throw new PalletOpeningTooLate('tracker.errors.opening_too_late', ['date' => Format::date(CarbonImmutable::parse((string) $first))], field: 'date');
            }

            $id = (string) DB::table('pallet_movement')->insertGetId($scope->where() + [
                'movement_date' => $date->toDateString(),
                'movement_type' => $type->code,
                'pallets' => $quantity,
                'source' => $source,
                'import_job_id' => $importJobId,
                'client_request_id' => $requestId,
                'created_by' => $by->id,
            ], 'id');

            $this->recalc($scope, $date);
            Audit::record('pallet_movement', $id, 'CREATE', null, $this->snapshot($id), $by->id);

            return $this->fresh($id);
        }, $requestId);
    }

    /**
     * An adjustment after a count (rule 10): the user gives what they counted
     * at the end of $date; the difference with the balance then is saved as
     * pallets in or out, with the count, the balance and the reason.
     */
    public function adjust(PalletScope $scope, CarbonImmutable $date, string $counted, string $reason, ?string $remarks, User $by, ?string $requestId = null, string $source = PalletMovement::MANUAL, ?string $importJobId = null): PalletMovement
    {
        $import = $source === PalletMovement::IMPORT;
        $this->allow($by, $import ? 'pallet.import' : 'pallet.adjust', 'tracker.errors.cannot_adjust');

        if ($requestId !== null && ($existing = $this->byRequest($requestId)) !== null) {
            return $existing;
        }

        $this->checkScope($scope, $by);
        $this->checkDate($scope, $date);
        $count = $this->quantity($counted, 'counted');

        if (! in_array($reason, $import ? [...self::REASONS, self::IMPORT_REASON] : self::REASONS, true)) {
            throw new PalletEntryInvalid('tracker.errors.reason_required', field: 'reason');
        }

        $remarks = $this->remarks($remarks);

        return $this->writeMovement(function () use ($scope, $date, $count, $reason, $remarks, $by, $requestId, $source, $importJobId) {
            $this->lock($scope);
            $this->checkAfterOpening($scope, $date);

            $system = PalletLedger::balanceOn($scope, $date);
            $difference = $count - $system;

            if ($difference === 0) {
                throw new PalletEntryInvalid('tracker.errors.no_difference', ['count' => Format::qty($count)], field: 'counted');
            }

            $id = (string) DB::table('pallet_movement')->insertGetId($scope->where() + [
                'movement_date' => $date->toDateString(),
                'movement_type' => PalletMovementTypes::adjustment($difference > 0 ? PalletMovementType::IN : PalletMovementType::OUT)->code,
                'pallets' => abs($difference),
                'counted_pallets' => $count,
                'system_pallets' => $system,
                'reason_code' => $reason,
                'remarks' => $remarks,
                'source' => $source,
                'import_job_id' => $importJobId,
                'client_request_id' => $requestId,
                'created_by' => $by->id,
            ], 'id');

            $this->recalc($scope, $date);
            Audit::record('pallet_movement', $id, 'CREATE', null, $this->snapshot($id), $by->id);

            return $this->fresh($id);
        }, $requestId);
    }

    /**
     * Closes a month for a warehouse: its movements can no longer change.
     * Only a month that has ended, and only after every earlier month with
     * movements is closed.
     */
    public function closeMonth(string $warehouseId, CarbonImmutable $month, User $by): PalletMonthClose
    {
        $this->allow($by, 'pallet.close', 'tracker.errors.cannot_close');
        $this->checkWarehouse($warehouseId, $by);
        $month = $month->startOfMonth();

        if ($month->toDateString() >= CompanyTime::today()->startOfMonth()->toDateString()) {
            throw new PalletMonthCloseRefused('tracker.errors.month_not_ended', ['month' => Format::month($month)]);
        }

        return DB::transaction(function () use ($warehouseId, $month, $by) {
            DB::select('SELECT fn_pallet_month_lock(?, TRUE)', [$warehouseId]);

            if ($this->isClosed($warehouseId, $month)) {
                throw new PalletMonthCloseRefused('tracker.errors.month_already_closed', ['month' => Format::month($month)]);
            }

            $open = DB::table('pallet_movement as m')
                ->where('m.warehouse_id', $warehouseId)
                ->whereNull('m.deleted_at')
                ->where('m.movement_date', '<', $month->toDateString())
                ->whereNotExists(fn ($closed) => $closed->from('pallet_month_close as c')
                    ->whereColumn('c.warehouse_id', 'm.warehouse_id')
                    ->whereNull('c.reopened_at')
                    ->whereRaw("c.month >= date_trunc('month', m.movement_date)::date"))
                ->min('m.movement_date');

            if ($open !== null) {
                throw new PalletMonthCloseRefused('tracker.errors.earlier_month_open', ['month' => Format::month(CarbonImmutable::parse((string) $open))]);
            }

            $id = (string) DB::table('pallet_month_close')->insertGetId([
                'warehouse_id' => $warehouseId,
                'month' => $month->toDateString(),
                'closed_by' => $by->id,
            ], 'id');

            Audit::record('pallet_month_close', $id, 'CLOSE', null, ['warehouse_id' => $warehouseId, 'month' => $month->toDateString()], $by->id);

            return PalletMonthClose::query()->withoutGlobalScopes()->findOrFail($id);
        });
    }

    /**
     * Reopens the latest closed month of a warehouse, with a reason. A month
     * with a later closed month stays closed: reopen that one first.
     */
    public function reopenMonth(string $warehouseId, CarbonImmutable $month, string $reason, User $by): void
    {
        $this->allow($by, 'pallet.reopen', 'tracker.errors.cannot_reopen');
        $this->checkWarehouse($warehouseId, $by);
        $month = $month->startOfMonth();
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
            throw new PalletMonthCloseRefused('tracker.errors.reopen_reason_required', ['max' => self::REASON_MAX]);
        }

        DB::transaction(function () use ($warehouseId, $month, $reason, $by) {
            DB::select('SELECT fn_pallet_month_lock(?, TRUE)', [$warehouseId]);

            $close = DB::table('pallet_month_close')
                ->where('warehouse_id', $warehouseId)
                ->where('month', $month->toDateString())
                ->whereNull('reopened_at')
                ->lockForUpdate()
                ->first();

            if ($close === null) {
                throw new PalletMonthCloseRefused('tracker.errors.month_not_closed', ['month' => Format::month($month)]);
            }

            $later = DB::table('pallet_month_close')
                ->where('warehouse_id', $warehouseId)
                ->where('month', '>', $month->toDateString())
                ->whereNull('reopened_at')
                ->max('month');

            if ($later !== null) {
                throw new PalletMonthCloseRefused('tracker.errors.later_month_closed', ['month' => Format::month(CarbonImmutable::parse((string) $later))]);
            }

            DB::table('pallet_month_close')->where('id', $close->id)->update([
                'reopened_at' => CompanyTime::now(),
                'reopened_by' => $by->id,
                'reopen_reason' => $reason,
            ]);

            Audit::record('pallet_month_close', (string) $close->id, 'REOPEN', ['warehouse_id' => $warehouseId, 'month' => $month->toDateString()], ['reason' => $reason], $by->id);
        });
    }

    /** Whether $date is locked for the warehouse: in a closed month, or before one (closed itself or not). */
    public function isClosed(string $warehouseId, CarbonImmutable $date): bool
    {
        return DB::table('pallet_month_close')
            ->where('warehouse_id', $warehouseId)
            ->where('month', '>=', $date->startOfMonth()->toDateString())
            ->whereNull('reopened_at')
            ->exists();
    }

    /**
     * A movement's header and quantities, checked and ready to store.
     *
     * @return array{movement_date: string, warehouse_id: string, customer_id: string, storage_status: string, movement_type: string, pallets: int, loose_boxes: int, pieces: int, cbm: string|null, pallets_wrapped: int, handled_pallets: int, overtime: int, remarks: string|null}
     */
    private function checkMovement(PalletMovementInput $input, PalletMovementType $type, User $by): array
    {
        $scope = new PalletScope($input->warehouseId, $input->customerId, $input->storageStatus);
        $this->checkScope($scope, $by);
        $this->checkDate($scope, $input->date);

        if ($input->operations() === [] || array_filter($input->operations(), fn (string $id) => ! Ids::valid($id)) !== []) {
            throw new PalletEntryInvalid('tracker.errors.document_required', field: 'document');
        }

        $pallets = $this->quantity($input->pallets, 'pallets');
        $boxes = $this->quantity($input->looseBoxes, 'loose_boxes');

        // Rule 1: pallets or loose boxes; the rest only comes with them.
        if ($pallets === 0 && $boxes === 0) {
            throw new PalletEntryInvalid('tracker.errors.pallets_or_boxes', field: 'pallets');
        }

        return [
            'movement_date' => $input->date->toDateString(),
            'warehouse_id' => $input->warehouseId,
            'customer_id' => $input->customerId,
            'storage_status' => $input->storageStatus,
            'movement_type' => $type->code,
            'pallets' => $pallets,
            'loose_boxes' => $boxes,
            'pieces' => $this->quantity($input->pieces, 'pieces'),
            'cbm' => $this->cbm($input->cbm),
            'pallets_wrapped' => $this->quantity($input->palletsWrapped, 'pallets_wrapped'),
            'handled_pallets' => $this->quantity($input->handledPallets, 'handled_pallets'),
            'overtime' => $this->quantity($input->overtime, 'overtime'),
            'remarks' => $this->remarks($input->remarks),
        ];
    }

    private function linkingType(string $code): PalletMovementType
    {
        $type = PalletMovementTypes::find($code);

        if ($type === null || ! $type->linksDocument()) {
            throw new PalletEntryInvalid('tracker.errors.type_required', field: 'type');
        }

        return $type;
    }

    /** Customer, warehouse (one the user works in) and storage status. */
    private function checkScope(PalletScope $scope, User $by): void
    {
        if (! Ids::valid($scope->customerId) || ! DB::table('customer')->where('id', $scope->customerId)->exists()) {
            throw new PalletEntryInvalid('tracker.errors.customer_required', field: 'customer');
        }

        $this->checkWarehouse($scope->warehouseId, $by);

        if (! array_key_exists($scope->storageStatus, StorageStatuses::all())) {
            throw new PalletEntryInvalid('tracker.errors.storage_required', field: 'storage_status');
        }
    }

    private function checkWarehouse(string $warehouseId, User $by): void
    {
        if (! Ids::valid($warehouseId) || ! $by->canAccessWarehouse($warehouseId)) {
            throw new PalletEntryInvalid('tracker.errors.warehouse_not_allowed', field: 'warehouse');
        }
    }

    /** Not in the future (the tracker records what happened) and not in a closed month. */
    private function checkDate(PalletScope $scope, CarbonImmutable $date): void
    {
        if ($date->toDateString() > CompanyTime::today()->toDateString()) {
            throw new PalletEntryInvalid('tracker.errors.future_date', field: 'date');
        }

        if ($this->isClosed($scope->warehouseId, $date)) {
            throw new PalletMonthClosed('tracker.errors.month_closed', ['month' => Format::month($date), 'warehouse' => $this->warehouseName($scope->warehouseId)], field: 'date');
        }
    }

    /** Not deleted, in a warehouse the user works in, in an open month. */
    private function checkEditable(PalletMovement $movement, User $by): void
    {
        if ($movement->isDeleted()) {
            throw new PalletEntryInvalid('tracker.errors.deleted');
        }

        if ($by->isCustomerUser() || ! $by->canAccessWarehouse((string) $movement->warehouse_id)) {
            throw new NotAllowed('tracker.errors.cannot_edit');
        }

        if ($this->isClosed((string) $movement->warehouse_id, $movement->movement_date)) {
            throw new PalletMonthClosed('tracker.errors.month_closed', ['month' => Format::month($movement->movement_date), 'warehouse' => $this->warehouseName((string) $movement->warehouse_id)]);
        }
    }

    /** The scope has its Opening and $date isn't before it. */
    private function checkAfterOpening(PalletScope $scope, CarbonImmutable $date): void
    {
        $opening = PalletLedger::opening($scope);

        if ($opening === null) {
            throw new PalletOpeningMissing('tracker.errors.opening_missing', $this->scopeParams($scope), field: 'storage_status');
        }

        if ($date->toDateString() < $opening->movement_date->toDateString()) {
            throw new PalletBeforeOpening('tracker.errors.before_opening', ['date' => Format::date($opening->movement_date)], field: 'date');
        }
    }

    /**
     * Each operation may be linked and isn't linked by another movement of
     * this type, warehouse and status; transfers ticked together go to (or
     * come from) one warehouse. Returns that other warehouse (null for
     * receipts and deliveries).
     */
    private function checkDocuments(PalletMovementInput $input, PalletMovementType $type, ?string $exceptMovementId = null): ?string
    {
        $others = [];

        foreach ($input->operations() as $transactionId) {
            $document = PalletDocuments::find($type, $input->customerId, $input->warehouseId, $transactionId);

            if ($document === null) {
                throw new PalletDocumentInvalid('tracker.errors.document_invalid', field: 'document');
            }

            if (PalletDocuments::takenBy($document['id'], $type, $input->warehouseId, $input->storageStatus, $exceptMovementId) !== null) {
                throw new PalletDocumentTaken('tracker.errors.document_taken', [
                    'reference' => $document['reference'],
                    'status' => (string) StorageStatuses::name($input->storageStatus),
                ], field: 'document');
            }

            $others[(string) $document['other_warehouse_id']] = true;
        }

        if (count($others) > 1) {
            throw new PalletDocumentInvalid($type->isIn() ? 'tracker.errors.transfers_one_origin' : 'tracker.errors.transfers_one_destination', field: 'document');
        }

        $other = (string) array_key_first($others);

        return $other === '' ? null : $other;
    }

    /**
     * Links the movement to its operations, then has the database check at
     * once what it otherwise checks at commit (a linking movement has at least
     * one operation).
     *
     * @param  list<string>  $transactionIds
     */
    private function link(string $movementId, array $transactionIds): void
    {
        DB::table('pallet_movement_operation')->insert(array_map(fn (string $id) => ['movement_id' => $movementId, 'transaction_id' => $id], $transactionIds));
        DB::statement('SET CONSTRAINTS trg_check_pallet_operations IMMEDIATE');
        DB::statement('SET CONSTRAINTS trg_check_pallet_operations DEFERRED');
    }

    /** Rule 5: pallets going out on $date leave no day from then on below 0. */
    private function checkAvailable(PalletMovementType $type, PalletScope $scope, CarbonImmutable $date, int $pallets, ?PalletMovement $except = null): void
    {
        if ($type->isIn() || $pallets === 0) {
            return;
        }

        $available = PalletLedger::availableOn($scope, $date, $except);

        if ($pallets > $available) {
            throw new PalletBalanceNegative('tracker.errors.not_enough', [
                'available' => Format::qty($available),
                'warehouse' => $this->warehouseName($scope->warehouseId),
                'date' => Format::date($date),
            ], $available);
        }
    }

    /** A whole number 0 … MAX_QTY as typed ("1,200" allowed); empty is 0. */
    private function quantity(string $typed, string $field): int
    {
        return self::parseQuantity($typed)
            ?? throw new PalletEntryInvalid('tracker.errors.whole_number', ['max' => Format::qty(self::MAX_QTY)], field: $field);
    }

    /** A quantity as typed (empty is 0), or null when it isn't a whole number 0 … MAX_QTY. */
    public static function parseQuantity(string $typed): ?int
    {
        $value = str_replace([',', ' '], '', trim($typed));

        if ($value === '') {
            return 0;
        }

        return preg_match('/^\d{1,7}$/', $value) === 1 && (int) $value <= self::MAX_QTY ? (int) $value : null;
    }

    /** CBM as typed is empty or a number with up to 3 decimals. */
    public static function validCbm(string $typed): bool
    {
        return preg_match('/^(\d{1,7}(\.\d{1,3})?)?$/', str_replace([',', ' '], '', trim($typed))) === 1;
    }

    /** CBM with up to 3 decimals, or null when left empty. */
    private function cbm(string $typed): ?string
    {
        $value = str_replace([',', ' '], '', trim($typed));

        if ($value === '') {
            return null;
        }

        if (! self::validCbm($value)) {
            throw new PalletEntryInvalid('tracker.errors.cbm_invalid', field: 'cbm');
        }

        return number_format((float) $value, 3, '.', '');
    }

    private function remarks(?string $remarks): ?string
    {
        $remarks = trim((string) $remarks);

        if (mb_strlen($remarks) > self::REMARKS_MAX) {
            throw new PalletEntryInvalid('tracker.errors.remarks_too_long', ['max' => self::REMARKS_MAX], field: 'remarks');
        }

        return $remarks === '' ? null : $remarks;
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
            throw new PalletEntryInvalid('tracker.errors.delete_reason_required', ['max' => self::REASON_MAX], field: 'reason');
        }

        return $reason;
    }

    /** Customer users never write the tracker. */
    private function allow(User $by, string $permission, string $message): void
    {
        if ($by->isCustomerUser() || ! $by->hasPermission($permission)) {
            throw new NotAllowed($message);
        }
    }

    /** Takes the scopes' locks, always in the same order (no deadlock between two edits). */
    private function lock(PalletScope ...$scopes): void
    {
        $unique = [];
        foreach ($scopes as $scope) {
            $unique[$scope->key()] = $scope;
        }
        ksort($unique);

        foreach ($unique as $scope) {
            DB::select('SELECT fn_pallet_lock(?, ?, ?)', [$scope->warehouseId, $scope->customerId, $scope->storageStatus]);
        }
    }

    /** The movement as it is now, locked; refused if deleted meanwhile. */
    private function lockRow(PalletMovement $movement): PalletMovement
    {
        DB::table('pallet_movement')->where('id', $movement->id)->lockForUpdate()->first();
        $current = $this->fresh((string) $movement->id);

        if ($current->isDeleted()) {
            throw new PalletEntryInvalid('tracker.errors.deleted');
        }

        return $current;
    }

    private function recalc(PalletScope $scope, CarbonImmutable $from): void
    {
        DB::select('SELECT fn_pallet_recalc(?, ?, ?, ?)', [$scope->warehouseId, $scope->customerId, $scope->storageStatus, $from->toDateString()]);
    }

    /**
     * Runs a write in a transaction; the database's refusals become the same
     * translated exceptions as the checks above (raw messages never reach the
     * screen).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function write(callable $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (QueryException $e) {
            throw $this->translate($e);
        }
    }

    /**
     * write() for a new movement: a form submitted twice at the same moment
     * (same request id) returns what the first one saved.
     *
     * @param  callable(): PalletMovement  $callback
     */
    private function writeMovement(callable $callback, ?string $requestId): PalletMovement
    {
        try {
            return DB::transaction($callback);
        } catch (QueryException $e) {
            if ($requestId !== null && str_contains($e->getMessage(), 'uq_pallet_movement_client_request') && ($existing = $this->byRequest($requestId)) !== null) {
                return $existing;
            }

            throw $this->translate($e);
        }
    }

    private function translate(QueryException $e): Throwable
    {
        $message = $e->getMessage();

        if (preg_match('/Pallet balance negative: warehouse=(\d+), customer=\d+, status=\w+, day=([\d-]+), closing=(-?\d+)/', $message, $match) === 1) {
            return new PalletBalanceNegative('tracker.errors.goes_negative', [
                'short' => Format::qty(abs((int) $match[3])),
                'warehouse' => $this->warehouseName($match[1]),
                'date' => Format::date(CarbonImmutable::parse($match[2])),
            ]);
        }

        if (preg_match('/Pallet month closed: warehouse=(\d+), month=([\d-]+)/', $message, $match) === 1) {
            return new PalletMonthClosed('tracker.errors.month_closed', ['month' => Format::month(CarbonImmutable::parse($match[2])), 'warehouse' => $this->warehouseName($match[1])], field: 'date');
        }

        return match (true) {
            str_contains($message, 'uq_pallet_movement_doc') => new PalletDocumentTaken('tracker.errors.document_taken_meanwhile', field: 'document'),
            str_contains($message, 'uq_pallet_opening') => new PalletOpeningExists('tracker.errors.opening_exists_meanwhile', field: 'pallets'),
            str_contains($message, 'Pallet opening missing') => new PalletOpeningMissing('tracker.errors.opening_missing_plain', field: 'storage_status'),
            str_contains($message, 'Pallet opening too late') => new PalletOpeningTooLate('tracker.errors.opening_too_late_plain', field: 'date'),
            str_contains($message, 'Pallet before opening') => new PalletBeforeOpening('tracker.errors.before_opening_plain', field: 'date'),
            str_contains($message, 'Pallet opening in use') => new PalletOpeningInUse('tracker.errors.opening_in_use'),
            str_contains($message, 'Pallet document required') => new PalletEntryInvalid('tracker.errors.document_required', field: 'document'),
            str_contains($message, 'Pallet document') => new PalletDocumentInvalid('tracker.errors.document_invalid', field: 'document'),
            str_contains($message, 'Pallet movement empty'), str_contains($message, 'ck_pallet_movement_extras') => new PalletEntryInvalid('tracker.errors.pallets_or_boxes', field: 'pallets'),
            default => $e,
        };
    }

    private function byRequest(string $requestId): ?PalletMovement
    {
        return Str::isUuid($requestId)
            ? PalletMovement::query()->withoutGlobalScopes()->where('client_request_id', $requestId)->first()
            : null;
    }

    private function fresh(string $id): PalletMovement
    {
        return PalletMovement::query()->withoutGlobalScopes()->findOrFail($id);
    }

    /**
     * What audit_log keeps of a movement.
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $id): array
    {
        $row = (array) DB::table('pallet_movement as m')
            ->where('m.id', $id)
            ->selectSub(self::references('m'), 'doc_no')
            ->addSelect([
                'm.movement_date', 'm.warehouse_id', 'm.customer_id', 'm.storage_status', 'm.movement_type',
                'm.external_doc_no', 'm.pallets', 'm.loose_boxes', 'm.pieces', 'm.cbm',
                'm.pallets_wrapped', 'm.handled_pallets', 'm.overtime', 'm.counted_pallets', 'm.system_pallets',
                'm.reason_code', 'm.remarks',
            ])
            ->first();

        return array_filter($row, fn ($value) => $value !== null);
    }

    /**
     * The numbers of a movement's operations, "DN-…045, DN-…046" ($alias: the
     * pallet_movement alias of the outer query).
     */
    public static function references(string $alias): Builder
    {
        return DB::table('pallet_movement_operation as po')
            ->join('stock_transaction as pt', 'pt.id', '=', 'po.transaction_id')
            ->whereColumn('po.movement_id', $alias.'.id')
            ->selectRaw("string_agg(pt.doc_no, ', ' ORDER BY po.id)");
    }

    /**
     * "customer", "status", "warehouse" for the Opening messages.
     *
     * @return array<string, string>
     */
    private function scopeParams(PalletScope $scope): array
    {
        return [
            'customer' => (string) DB::table('customer')->where('id', $scope->customerId)->value('name'),
            'status' => (string) StorageStatuses::name($scope->storageStatus),
            'warehouse' => $this->warehouseName($scope->warehouseId),
        ];
    }

    private function warehouseName(string $id): string
    {
        return (string) DB::table('warehouse')->where('id', $id)->value('name');
    }
}
