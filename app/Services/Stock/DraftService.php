<?php

namespace App\Services\Stock;

use App\Mail\DraftEmail;
use App\Models\Product;
use App\Models\StockDraft;
use App\Models\StockTransaction;
use App\Models\User;
use App\Services\Stock\Exceptions\AlreadyProcessed;
use App\Services\Stock\Exceptions\BatchDateMismatch;
use App\Services\Stock\Exceptions\DuplicateLine;
use App\Services\Stock\Exceptions\NotAllowed;
use App\Services\Stock\Exceptions\PostingRejected;
use App\Services\Stock\Exceptions\SerialProblem;
use App\Services\Stock\Exceptions\StockException;
use App\Support\Audit;
use App\Support\Batches;
use App\Support\CompanyTime;
use App\Support\Deliveries\StorageEmailNotifier;
use App\Support\Drafts\DraftNotifier;
use App\Support\Drafts\DraftTypes;
use App\Support\Drafts\DraftUi;
use App\Support\Format;
use App\Support\Ids;
use App\Support\Transactions\TransactionTypes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Draft receipts and orders: saving, editing and cancelling them, and
 * confirming them (with or without last changes) through
 * PostingService::confirmDraft(), the only step that touches stock.
 *
 * A draft is checked like the document it becomes, in the draft's
 * warehouse: items of the customer, units, whole quantities,
 * expiry dates, serial numbers, and for an order enough stock available now
 * (not reserved by another order). An order reserves its lines when saved
 * (Reservations): an edit releases what it held and reserves the new lines, a
 * cancel releases it. Each save runs in one DB::transaction with its audit entry.
 *
 * Who may do what: the type's create permission (or confirm permission) to
 * save and edit, confirm permission to confirm; staff only in their
 * warehouses; a customer user only for their customer, and for orders their
 * branches when linked to some (draft receipts have no branch). The same form
 * submitted twice creates one draft.
 */
final class DraftService
{
    /** Longest reference note, in characters (as on the transaction form). */
    public const MAX_NOTE = 200;

    /**
     * Form row key => stock_draft_line.id of the last save, so problems found
     * when confirming (reported by line id) can be shown on the form's row.
     *
     * @var array<string, string>
     */
    private array $lineIds = [];

    /** Whether the last store() changed the draft (an edit can save what was already there). */
    private bool $lastSaveChanged = false;

    public function __construct(
        private readonly Availability $availability,
        private readonly DocumentNumbers $numbers,
        private readonly PostingService $posting,
        private readonly DraftNotifier $notifier,
        private readonly Reservations $reservations,
    ) {}

    /**
     * Creates a draft ($draft null) or replaces an existing one's header and lines.
     *
     * @throws StockException with the form's row key as row; nothing is saved
     */
    public function save(DraftInput $input, User $by, ?StockDraft $draft = null): StockDraft
    {
        $kind = DraftTypes::get($input->type);

        if ($draft === null && ($existing = $this->alreadySaved($input, $by))) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($kind, $input, $by, $draft) {
                $saved = $this->store($kind, $input, $by, $draft);

                // Tell the people who can confirm the draft: once when it is added, and
                // on each edit that changed something (in this transaction: a failed save tells nobody).
                if ($draft === null) {
                    $this->notifier->saved((string) $saved->id, DraftEmail::CREATED, $by);
                } elseif ($this->lastSaveChanged) {
                    $this->notifier->saved((string) $saved->id, DraftEmail::UPDATED, $by);
                }

                return $saved;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two submissions of the same form at the same moment: the other one saved it.
            return ($draft === null ? $this->alreadySaved($input, $by) : null) ?? throw $e;
        }
    }

    /**
     * Confirms a draft, after saving $changes to it in the same transaction
     * ("Save and confirm": the confirmer corrects quantities first). When the
     * confirmation fails, the changes are not kept either.
     *
     * @param  string|null  $version  stock_draft.updated_at as the user saw it: a draft changed since is not confirmed
     * @return list<StockTransaction> the document created (one, in the draft's warehouse)
     *
     * @throws StockException
     */
    public function confirm(StockDraft $draft, User $by, ?DraftInput $changes = null, ?string $version = null): array
    {
        $this->lineIds = [];

        return DB::transaction(function () use ($draft, $by, $changes, $version) {
            $header = DB::table('stock_draft')->where('id', $draft->id)->lockForUpdate()->first();

            if ($changes !== null) {
                $draft = $this->store(DraftTypes::get($header->transaction_type), $changes, $by, $draft);
            } elseif ($version !== null && $header->status === 'DRAFT' && $version !== $header->updated_at) {
                throw $this->changed($header);
            }

            return $this->posting->confirmDraft($draft, $by);
        });
    }

    /**
     * Changes a confirmed Order whose Delivery note is still Confirmed (not
     * dispatched): the Order gets $input's lines, delivery date and note, and
     * its Delivery note is written again from it, keeping its number. Staff
     * with stock.out.edit in the note's warehouse only; the customer,
     * warehouse and branch stay as they are. All in one transaction: when the
     * new lines can't be reserved, nothing changes.
     *
     * @return StockTransaction the Delivery note, updated
     *
     * @throws StockException with the form's row key as row
     */
    public function editConfirmed(StockDraft $order, DraftInput $input, User $by): StockTransaction
    {
        $kind = DraftTypes::get($input->type);
        $this->lineIds = [];

        $note = DB::transaction(function () use ($kind, $order, $input, $by) {
            // The note first, as Dispatch and Cancel lock it: they wait for this edit, or it for them.
            $note = DB::table('stock_transaction')
                ->where('draft_id', $order->id)
                ->whereIn('status', ['CONFIRMED', 'DISPATCHED', 'POSTED'])
                ->lockForUpdate()
                ->first();

            if ($note === null) {
                throw new AlreadyProcessed('deliveries.errors.cancelled');
            }

            self::assertNoteEditable($note);

            if (! self::mayEditConfirmed($by, $note) || $kind->receives()) {
                throw new NotAllowed('deliveries.errors.cannot_edit');
            }

            $header = DB::table('stock_draft')->where('id', $order->id)->lockForUpdate()->first();

            // Who and where it is for stay as they are: only the lines, dates and note change.
            if ($input->customerId !== (string) $header->customer_id
                || $input->warehouseId !== (string) $header->warehouse_id
                || $input->branchId !== ($header->customer_branch_id === null ? null : (string) $header->customer_branch_id)) {
                throw new NotAllowed('deliveries.errors.cannot_edit');
            }

            // What the note holds is the Order's to use again; its new lines are reserved by store().
            $this->reservations->releaseDeliveryNote((string) $note->id);
            $this->store($kind, $input, $by, $order, confirmedNote: true);
            $this->posting->rebuildDeliveryNote($note, $by);

            return $note;
        });

        // The customer's storage emails get the note again (queued after commit).
        if ($this->lastSaveChanged) {
            app(StorageEmailNotifier::class)->confirmed((string) $note->id, updated: true);
        }

        return StockTransaction::withoutGlobalScopes()->findOrFail($note->id);
    }

    /**
     * Whether $by may change this Delivery note (stock_transaction row or
     * model) while it is Confirmed: its type's edit permission (stock.out.edit)
     * in its warehouse, staff only (a customer asks the warehouse).
     */
    public static function mayEditConfirmed(User $by, object $note): bool
    {
        $permission = TransactionTypes::get($note->transaction_type)->editPermission();

        return $permission !== null
            && ! $by->isCustomerUser()
            && $by->hasPermission($permission)
            && $by->canAccessWarehouse((string) $note->warehouse_id);
    }

    /**
     * A Delivery note (row) can be changed only while Confirmed: "already
     * dispatched by Nour at 10:42" once it has left.
     */
    private static function assertNoteEditable(object $note): void
    {
        $by = fn (?string $userId) => (string) DB::table('app_user')->where('id', $userId)->value('full_name');
        $at = fn (?string $time) => $time === null ? '' : Format::dateTime(CarbonImmutable::parse($time));

        match ($note->status) {
            'CONFIRMED' => null,
            'DISPATCHED' => throw new AlreadyProcessed('deliveries.errors.already_dispatched', ['name' => $by($note->dispatched_by), 'time' => $at($note->dispatched_at)]),
            'POSTED' => throw new AlreadyProcessed('deliveries.errors.already_delivered', ['name' => $by($note->delivered_by), 'time' => $at($note->delivered_at)]),
            default => throw new AlreadyProcessed('deliveries.errors.cancelled'),
        };
    }

    /**
     * Cancels a draft that is not confirmed yet; nothing else changes.
     *
     * @throws StockException with field `reason` when the reason is missing
     */
    public function cancel(StockDraft $draft, User $by, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new PostingRejected('stock.errors.cancel_reason_required', [], null, 'reason');
        }

        if (mb_strlen($reason) > PostingService::MAX_REASON) {
            throw new PostingRejected('settings.errors.too_long', ['max' => PostingService::MAX_REASON], null, 'reason');
        }

        DB::transaction(function () use ($draft, $by, $reason) {
            $header = DB::table('stock_draft')->where('id', $draft->id)->lockForUpdate()->first();
            $kind = DraftTypes::get($header->transaction_type);

            $this->assertStillDraft($header);

            if (! $by->hasPermission($kind->cancelPermission()) || ! self::canSee($header, $by)) {
                throw new NotAllowed('drafts.errors.cannot_cancel');
            }

            // An order's stock is available again.
            $this->reservations->releaseOrder($header->id);

            DB::table('stock_draft')->where('id', $header->id)->update([
                'status' => 'CANCELLED',
                'cancel_reason' => $reason,
                'updated_by' => $by->id,
                'updated_at' => now(),
            ]);

            Audit::record('stock_draft', $header->id, 'CANCEL',
                ['doc_no' => $header->doc_no, 'status' => 'DRAFT'],
                ['doc_no' => $header->doc_no, 'status' => 'CANCELLED', 'reason' => $reason],
                $by->id,
            );

            $this->notifier->cancelled((string) $header->id, $by, $reason);
        });
    }

    /**
     * The form row a draft line id (from a problem found when confirming) was saved from, if any.
     */
    public function rowOf(?string $lineId): ?string
    {
        $key = $lineId === null ? false : array_search($lineId, $this->lineIds, true);

        return $key === false ? $lineId : (string) $key;
    }

    /**
     * Whether $by may see a draft (header row): the same rule as DraftScope.
     */
    public static function canSee(object $header, User $by): bool
    {
        if ($by->isCustomerUser()) {
            return $by->canUseBranch(self::branchOf($header), $header->customer_id);
        }

        return $header->created_by === $by->id || $by->canAccessWarehouse((string) $header->warehouse_id);
    }

    /**
     * The branch that limits who sees a draft (header row): an Order's; none
     * for a draft receipt, even one saved with a branch before they had none.
     */
    public static function branchOf(object $header): ?string
    {
        return DraftTypes::get($header->transaction_type)->hasBranch() && $header->customer_branch_id !== null
            ? (string) $header->customer_branch_id
            : null;
    }

    /**
     * @param  bool  $confirmedNote  editConfirmed(): the Order is confirmed already and its
     *                               Delivery note still Confirmed (checked there, with its own permission)
     */
    private function store(DraftUi $kind, DraftInput $input, User $by, ?StockDraft $draft, bool $confirmedNote = false): StockDraft
    {
        if ($draft !== null) {
            $header = DB::table('stock_draft')->where('id', $draft->id)->lockForUpdate()->first();

            if (! $confirmedNote || $header->status !== 'POSTED') {
                $this->assertStillDraft($header);
            }

            if ($input->version !== null && $input->version !== $header->updated_at) {
                throw $this->changed($header);
            }

            $canEdit = $confirmedNote || $by->hasPermission($kind->createPermission()) || $by->hasPermission($kind->confirmPermission());

            if (! $canEdit || ! self::canSee($header, $by) || $header->transaction_type !== $kind->code) {
                throw new NotAllowed('drafts.errors.cannot_edit');
            }
        } elseif (! $by->hasPermission($kind->createPermission())) {
            throw new NotAllowed('drafts.errors.cannot_create');
        }

        $this->checkHeader($kind, $input, $by);

        if ($input->lines === []) {
            throw new PostingRejected('transactions.form.add_a_line');
        }

        // An order being edited gives back what it held, so its own stock counts as
        // available to it; the new lines are reserved below (all in this transaction).
        if ($draft !== null && ! $kind->receives()) {
            $this->reservations->releaseOrder($draft->id);
        }

        $lines = $this->prepareLines($kind, $input);
        $values = [
            'customer_id' => $input->customerId,
            // Orders only (DraftUi::hasBranch()); an edited draft receipt drops one from before.
            'customer_branch_id' => $kind->hasBranch() ? $input->branchId : null,
            'warehouse_id' => $input->warehouseId,
            'document_date' => $input->date->toDateString(),
            'reference_note' => filled($input->note) ? trim((string) $input->note) : null,
            // Orders only (DraftUi::hasDelivery()).
            'delivery_date' => $kind->hasDelivery() ? $input->deliveryDate?->toDateString() : null,
            'priority' => $kind->hasDelivery() ? $input->priority : null,
            'updated_at' => now(),
        ];

        if ($draft === null) {
            $before = null;
            $id = (string) DB::table('stock_draft')->insertGetId($values + [
                'doc_no' => $this->numbers->forDraft($kind, (string) $input->customerId, CompanyTime::now()->year),
                'transaction_type' => $kind->code,
                'status' => 'DRAFT',
                'client_request_id' => $this->requestId($input),
                'created_by' => $by->id,
            ], 'id');
        } else {
            $id = $draft->id;
            $before = $this->snapshot($id);
            DB::table('stock_draft')->where('id', $id)->update($values + ['updated_by' => $by->id]);
            DB::table('stock_draft_line')->where('draft_id', $id)->delete();
        }

        $lineNo = 0;
        $this->lineIds = [];

        foreach ($lines as $key => $line) {
            $this->lineIds[$key] = (string) DB::table('stock_draft_line')->insertGetId([
                'draft_id' => $id,
                'line_no' => ++$lineNo,
                'product_id' => $line['product']->id,
                'unit_id' => $line['unit_id'],
                'qty_entered' => $line['qty'],
                'qty_base' => $line['qty_base'],
                'expiry_date' => $line['expiry'],
                'batch_no' => $line['batch'] === '' ? null : $line['batch'],
                'serials' => json_encode($line['serials']),
            ], 'id');
        }

        // An order holds its stock until it is delivered or cancelled.
        if (! $kind->receives()) {
            $this->reservations->reserveOrder($input->warehouseId, $input->customerId, array_map(fn (array $line, string $key) => [
                'draft_line_id' => $this->lineIds[$key],
                'product' => $line['product'],
                'qty_base' => $line['qty_base'],
                'expiry' => $line['expiry'],
                'batch' => $line['batch'],
                'serials' => $line['serials'],
                'key' => $key,
            ], $lines, array_map('strval', array_keys($lines))));
        }

        $after = $this->snapshot($id);
        $this->lastSaveChanged = $before !== $after;

        if ($before !== $after) {
            Audit::record('stock_draft', $id, $draft === null ? 'CREATE' : 'UPDATE', $before, $after, $by->id);
        }

        return StockDraft::withoutGlobalScopes()->findOrFail($id);
    }

    /**
     * Customer (theirs, for a customer user), for an order a branch of that
     * customer that the user may use, an active warehouse of theirs, date not
     * in the future, a reference note that fits.
     */
    private function checkHeader(DraftUi $kind, DraftInput $input, User $by): void
    {
        if (! DB::table('customer')->where('id', $input->customerId)->where('active', true)->exists()
            || ($by->isCustomerUser() && $input->customerId !== $by->customer_id)) {
            throw new PostingRejected('stock.errors.customer_inactive', [], null, 'customer');
        }

        if ($kind->hasBranch()) {
            if (! Ids::valid($input->branchId)
                || ! DB::table('customer_branch')->where('id', $input->branchId)->where('customer_id', $input->customerId)->where('active', true)->exists()) {
                throw new PostingRejected('drafts.errors.branch_required', [], null, 'branch');
            }

            if (! $by->canUseBranch($input->branchId, $input->customerId)) {
                throw new NotAllowed('drafts.errors.branch_not_allowed', [], null, 'branch');
            }
        }

        if (! DB::table('warehouse')->where('id', $input->warehouseId)->where('active', true)->exists()) {
            throw new PostingRejected('drafts.errors.choose_warehouse', [], null, 'warehouse');
        }

        if (! $by->canAccessWarehouse($input->warehouseId)) {
            throw new NotAllowed('stock.errors.warehouse_not_allowed', [], null, 'warehouse');
        }

        if ($input->date->toDateString() > CompanyTime::now()->toDateString()) {
            throw new PostingRejected('transactions.form.errors.date_future', [], null, 'date');
        }

        if (mb_strlen((string) $input->note) > self::MAX_NOTE) {
            throw new PostingRejected('settings.errors.too_long', ['max' => self::MAX_NOTE], null, 'reference');
        }

        if (! $kind->hasDelivery()) {
            return;
        }

        if ($input->deliveryDate === null) {
            throw new PostingRejected('drafts.errors.delivery_date_required', [], null, 'delivery_date');
        }

        if ($input->deliveryDate->toDateString() < $input->date->toDateString()) {
            throw new PostingRejected('drafts.errors.delivery_date_before', [], null, 'delivery_date');
        }

        if (! array_key_exists((string) $input->priority, DraftTypes::priorityOptions())) {
            throw new PostingRejected('drafts.errors.priority_required', [], null, 'priority');
        }
    }

    /**
     * Checks every line as the document it becomes would; returns what to save.
     *
     * @return array<string, array{product: Product, unit_id: string, qty: int, qty_base: float, expiry: string|null, batch: string|null, serials: list<string>}>
     */
    private function prepareLines(DraftUi $kind, DraftInput $input): array
    {
        /** @var Collection<string, Product> $products */
        $products = Product::withoutGlobalScopes()
            ->with(['baseUnit', 'units.unit'])
            ->where('customer_id', $input->customerId)
            ->where('active', true)
            ->findMany(array_map(fn (DraftLineInput $line) => $line->productId, $input->lines))
            ->keyBy('id');
        $seen = [];
        $rows = [];
        $keys = []; // rule 12: line key => [row key, row number]
        $number = 0;

        foreach ($input->lines as $key => $line) {
            $number++;
            $product = $products[$line->productId] ?? throw new PostingRejected('transactions.form.errors.choose_item', [], $key, 'item');
            $converter = $product->converter();

            if ($product->is_service && ! $kind->type->allowsServices()) {
                throw new PostingRejected('transactions.form.errors.service_not_here', [
                    'item' => $product->name(),
                    'type' => $kind->type->label('singular'),
                ], $key, 'item');
            }

            if (! $converter->has($line->unit)) {
                throw new PostingRejected('transactions.form.errors.choose_unit', [], $key, 'unit');
            }

            $qty = trim((string) $line->qty);

            if (! PostingService::whole($qty)) {
                throw new PostingRejected('transactions.form.errors.number', [], $key, 'qty');
            }

            if ((int) $qty <= 0) {
                throw new PostingRejected('transactions.form.errors.more_than_zero', [], $key, 'qty');
            }

            $qtyBase = $converter->toBase($qty, $line->unit);

            if (PostingService::tooLarge($qty, $qtyBase)) {
                throw PostingService::tooLargeError($key);
            }

            if (round($qtyBase, 4) != $qtyBase) {
                throw new PostingRejected('stock.errors.not_exact', [], $key, 'qty');
            }

            if ($product->track_serial && $product->track_expiry) {
                throw new PostingRejected('stock.errors.serial_and_expiry', [], $key, 'item');
            }

            $expiry = null;
            $batch = null;

            if ($product->track_expiry) {
                $expiry = $this->expiry($line->expiry, $key)
                    ?? throw new PostingRejected($kind->receives() ? 'transactions.form.errors.expiry_required' : 'transactions.form.errors.expiry_choose', [], $key, 'expiry');
                $batch = $kind->receives()
                    ? $this->typedBatch($product, $line, $expiry, $seen, $key)
                    : $this->pickedBatch($product, $line, $input->warehouseId, $input->customerId, $expiry, $key);
            }

            // Rule 12: the lines become one document, which may not repeat a line.
            $lineKey = $kind->type->lineKey($product->id, $line->unit, $expiry, $product->track_expiry, $batch);

            if (isset($keys[$lineKey])) {
                [$message, $params] = $kind->type->duplicateMessage($product->name(), $line->unit, $expiry, $product->track_expiry, $keys[$lineKey]['number'], $batch);

                throw new DuplicateLine($message, $params, (string) $key, $keys[$lineKey]['key']);
            }

            $keys[$lineKey] = ['key' => (string) $key, 'number' => $number];

            $serials = $product->track_serial ? $this->serials($kind, $product, $line, $input->warehouseId, $qtyBase, $seen, $key) : [];

            // A service has no stock to check.
            if (! $kind->receives() && ! $product->is_service) {
                $this->checkStock($product, $input->warehouseId, $input->customerId, $expiry, $batch, $qtyBase, $seen, $key);
            }

            $rows[$key] = [
                'product' => $product,
                'unit_id' => $product->units->firstWhere('unit.code', $line->unit)->unit_id,
                'qty' => (int) $qty,
                'qty_base' => $qtyBase,
                'expiry' => $expiry,
                'batch' => $batch,
                'serials' => $serials,
            ];
        }

        return $rows;
    }

    /**
     * Serial-numbered items: one distinct serial per piece. Coming in, none may
     * be in stock already; going out, each must be in stock in the draft's warehouse.
     *
     * @param  array<string, mixed>  $seen
     * @return list<string>
     */
    private function serials(DraftUi $kind, Product $product, DraftLineInput $line, string $warehouseId, float $qtyBase, array &$seen, string $key): array
    {
        $serials = array_values(array_filter(array_map('trim', $line->serials), fn (string $serial) => $serial !== ''));

        foreach ($serials as $serial) {
            if (isset($seen['serial|'.$product->id.'|'.$serial])) {
                throw new SerialProblem('stock.errors.serial_twice', ['serial' => $serial], $serial, $key);
            }

            $seen['serial|'.$product->id.'|'.$serial] = true;
        }

        if (floor($qtyBase) != $qtyBase || count($serials) !== (int) $qtyBase) {
            throw new PostingRejected('stock.errors.serial_count', ['count' => Format::qty($qtyBase)], $key, 'serials');
        }

        if ($kind->receives()) {
            $inStock = DB::table('serial_number')
                ->where('product_id', $product->id)
                ->whereIn('serial_no', $serials)
                ->whereIn('status', ['IN_STOCK', 'IN_TRANSIT'])
                ->value('serial_no');

            if ($inStock !== null) {
                throw new SerialProblem('stock.errors.serial_in_stock', ['serial' => $inStock], $inStock, $key);
            }

            return $serials;
        }

        $here = DB::table('serial_number')
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'IN_STOCK')
            ->whereIn('serial_no', $serials)
            ->pluck('serial_no')
            ->all();

        foreach ($serials as $serial) {
            if (! in_array($serial, $here, true)) {
                throw new SerialProblem('stock.errors.serial_not_in_stock', ['serial' => $serial], $serial, $key);
            }
        }

        return $serials;
    }

    /**
     * Order: enough in stock now in the draft's warehouse (of the line's lot,
     * expiry date + batch, which must not have expired), after earlier lines
     * of the same item.
     *
     * @param  array<string, mixed>  $seen
     */
    private function checkStock(Product $product, string $warehouseId, string $customerId, ?string $expiry, ?string $batch, float $qtyBase, array &$seen, string $key): void
    {
        $seenKey = 'qty|'.$warehouseId.'|'.$product->id.'|'.Batches::key($expiry, $batch);

        if ($expiry !== null) {
            $lot = collect($this->availability->rows($warehouseId, $customerId, $product->id))->firstWhere('lot', Batches::key($expiry, $batch))
                ?? throw new PostingRejected('transactions.form.errors.expiry_not_here', [], $key, 'expiry');

            if ($lot['expired']) {
                throw new PostingRejected('stock.errors.expiry_expired', ['date' => Format::date(CarbonImmutable::parse($expiry))], $key, 'expiry');
            }

            $available = $lot['qty'];
        } else {
            $available = $this->availability->quantity($warehouseId, $customerId, $product->id, excludeExpired: true);
        }

        $taken = $seen[$seenKey] ?? 0.0;

        if ($available - $taken < $qtyBase - 1e-9) {
            throw Availability::notEnough($product, $warehouseId, max($available - $taken, 0), $qtyBase, row: $key);
        }

        $seen[$seenKey] = $taken + $qtyBase;
    }

    /**
     * Draft receipt: the batch number typed (required for expiry items). A
     * batch already known for the item keeps its expiry date, also between the
     * lines of this draft.
     *
     * @param  array<string, mixed>  $seen
     */
    private function typedBatch(Product $product, DraftLineInput $line, string $expiry, array &$seen, string $key): string
    {
        $batch = $this->batch($line, $key);

        if ($batch === '') {
            throw new PostingRejected('transactions.form.errors.batch_required', [], $key, 'batch');
        }

        $known = $seen['batch|'.$product->id.'|'.$batch] ?? Batches::dates($product->id, [$batch])[$batch] ?? null;

        if ($known !== null && $known !== $expiry) {
            throw new BatchDateMismatch(['batch' => $batch, 'item' => $product->name(), 'date' => Format::date(CarbonImmutable::parse($known))], $key);
        }

        $seen['batch|'.$product->id.'|'.$batch] = $expiry;

        return $batch;
    }

    /**
     * Order: the batch picked ('' = stock without a batch). None named: the
     * only batch of that date in the draft's warehouse; with several, the user
     * must choose.
     */
    private function pickedBatch(Product $product, DraftLineInput $line, string $warehouseId, string $customerId, string $expiry, string $key): string
    {
        if ($line->batch !== null) {
            return $this->batch($line, $key);
        }

        $batches = $this->availability->batchesOn($warehouseId, $customerId, $product->id, $expiry);

        return match (count($batches)) {
            0 => '',
            1 => $batches[0],
            default => throw new PostingRejected('transactions.form.errors.batch_choose', [], $key, 'batch'),
        };
    }

    /** The line's batch number as kept (Batches::normalize()), '' when none. */
    private function batch(DraftLineInput $line, string $key): string
    {
        $batch = Batches::normalize($line->batch);

        if (mb_strlen($batch) > Batches::MAX) {
            throw new PostingRejected('settings.errors.too_long', ['max' => Batches::MAX], $key, 'batch');
        }

        if (str_contains($batch, '|')) {
            throw new PostingRejected('transactions.form.errors.batch_invalid', [], $key, 'batch');
        }

        return $batch;
    }

    private function expiry(?string $expiry, string $key): ?string
    {
        $expiry = trim((string) $expiry);

        if ($expiry === '') {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $expiry);

        if (! $date || $date->toDateString() !== $expiry) {
            throw new PostingRejected('transactions.form.errors.expiry_invalid', [], $key, 'expiry');
        }

        return $expiry;
    }

    private function assertStillDraft(object $header): void
    {
        if ($header->status === 'DRAFT') {
            return;
        }

        if ($header->status === 'CANCELLED') {
            throw new AlreadyProcessed('drafts.errors.already_cancelled');
        }

        throw new AlreadyProcessed('drafts.errors.already_confirmed', [
            'name' => (string) DB::table('app_user')->where('id', $header->confirmed_by)->value('full_name'),
            'time' => $header->confirmed_at === null ? '' : Format::dateTime(CarbonImmutable::parse($header->confirmed_at)),
        ]);
    }

    /**
     * "Nour changed this draft meanwhile — open it again to see the changes."
     */
    private function changed(object $header): AlreadyProcessed
    {
        return new AlreadyProcessed('drafts.errors.changed', [
            'name' => (string) DB::table('app_user')->where('id', $header->updated_by ?? $header->created_by)->value('full_name'),
        ]);
    }

    /**
     * What audit_log keeps of a draft: header and lines.
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $id): array
    {
        $header = DB::table('stock_draft')->where('id', $id)->first();

        return [
            'doc_no' => $header->doc_no,
            'customer_id' => $header->customer_id,
            'branch_id' => $header->customer_branch_id,
            'warehouse_id' => $header->warehouse_id,
            'date' => $header->document_date,
            'note' => $header->reference_note,
            ...($header->priority === null ? [] : ['delivery_date' => $header->delivery_date, 'priority' => $header->priority]),
            'lines' => DB::table('stock_draft_line as l')
                ->join('unit as u', 'u.id', '=', 'l.unit_id')
                ->where('l.draft_id', $id)
                ->orderBy('l.line_no')
                ->get(['l.product_id', 'u.code as unit', 'l.qty_entered', 'l.expiry_date', 'l.batch_no', 'l.serials'])
                ->map(fn ($line) => [
                    'product_id' => $line->product_id,
                    'unit' => $line->unit,
                    'qty' => (float) $line->qty_entered,
                    'expiry' => $line->expiry_date,
                    ...($line->batch_no === null ? [] : ['batch' => $line->batch_no]),
                    'serials' => json_decode((string) $line->serials, true) ?: [],
                ])
                ->all(),
        ];
    }

    private function alreadySaved(DraftInput $input, User $by): ?StockDraft
    {
        $requestId = $this->requestId($input);

        return $requestId === null ? null : StockDraft::withoutGlobalScopes()
            ->where('client_request_id', $requestId)
            ->where('created_by', $by->id)
            ->first();
    }

    private function requestId(DraftInput $input): ?string
    {
        return Str::isUuid($input->requestId) ? strtolower((string) $input->requestId) : null;
    }
}
