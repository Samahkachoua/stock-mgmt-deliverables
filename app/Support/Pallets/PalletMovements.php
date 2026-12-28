<?php

namespace App\Support\Pallets;

use App\Models\PalletMovement;
use App\Models\PalletMovementType;
use App\Services\Pallets\PalletLedgerService;
use App\Support\CompanyTime;
use App\Support\DateRange;
use App\Support\Drafts\DraftTypes;
use App\Support\Format;
use App\Support\StorageStatuses;
use App\Support\Transactions\TransactionTypes;
use App\Support\Transactions\TypeUi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Daily tracker movements as the pages show them: the list's rows, one
 * movement with its summary and activity. Always through the PalletMovement
 * model, so the user's warehouses and customer limit what is found. Deleted
 * movements are left out.
 *
 * @phpstan-type MovementRow array{id: string, date: CarbonImmutable, type: string, reference: string|null, customer: string, warehouse: string, storage_status: string, pallets: string, boxes: string, created_by: string}
 */
final class PalletMovements
{
    /** Pages with a sidebar entry of their own, and Set opening under Opening pallets. */
    private const PAGES = [
        '' => 'daily-tracker',
        'openings' => 'tracker-opening',
        'opening' => 'tracker-opening.create',
        'adjustment' => 'tracker-adjustment',
        'month-close' => 'tracker-month-close',
    ];

    /** The list, form, details, openings, set opening, adjustment and month close routes. */
    public static function route(string $name = '', ?string $id = null): string
    {
        return route(self::PAGES[$name] ?? 'daily-tracker.'.$name, $id === null ? [] : ['movement' => $id]);
    }

    public static function typeLabel(string $type): string
    {
        return __('tracker.types.'.$type);
    }

    /**
     * @return array<string, string> movement type => label, in order
     */
    public static function typeOptions(): array
    {
        return array_map(fn (PalletMovementType $type) => self::typeLabel($type->code), PalletMovementTypes::all());
    }

    /**
     * @return array<string, string> storage status => name, in order
     */
    public static function storageOptions(): array
    {
        return collect(array_keys(StorageStatuses::all()))->mapWithKeys(fn (string $code) => [$code => (string) StorageStatuses::name($code)])->all();
    }

    /** The operation type whose icon and colour a movement type is drawn with. */
    public static function look(string $type): TypeUi
    {
        $movementType = PalletMovementTypes::get($type);

        return TransactionTypes::get($movementType->document_type ?? ($movementType->is_opening ? 'OPENING_BALANCE' : 'ADJUSTMENT'));
    }

    /** "+5" / "-3", what a movement does to the balance (a plain minus, so Excel reads a number). */
    public static function signed(int $effect): string
    {
        return $effect === 0 ? '0' : ($effect > 0 ? '+' : '-').Format::qty(abs($effect));
    }

    /**
     * One page of movements, newest day first.
     *
     * @param  array{search?: string, customer?: string, warehouse?: string, type?: string, storage?: string, dates?: DateRange}  $filters
     * @return LengthAwarePaginator<int, MovementRow>
     */
    public static function page(array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $like = '%'.addcslashes(mb_strtolower(trim($filters['search'] ?? '')), '\\%_').'%';

        return PalletMovement::query()
            ->active()
            ->join('customer', 'customer.id', '=', 'pallet_movement.customer_id')
            ->join('warehouse', 'warehouse.id', '=', 'pallet_movement.warehouse_id')
            ->join('app_user', 'app_user.id', '=', 'pallet_movement.created_by')
            ->when($like !== '%%', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereExists(fn ($number) => $number->from('pallet_movement_operation as po')
                    ->join('stock_transaction as pt', 'pt.id', '=', 'po.transaction_id')
                    ->whereColumn('po.movement_id', 'pallet_movement.id')
                    ->where(fn ($match) => $match->whereRaw('lower(pt.doc_no) like ?', [$like])->orWhereRaw('lower(pt.old_doc_no) like ?', [$like])))
                ->orWhereRaw('lower(pallet_movement.external_doc_no) like ?', [$like])
                ->orWhereRaw('lower(pallet_movement.remarks) like ?', [$like])
                ->orWhereRaw('lower(customer.name) like ?', [$like])))
            ->when($filters['customer'] ?? '', fn (Builder $query, string $id) => $query->where('pallet_movement.customer_id', $id))
            ->when($filters['warehouse'] ?? '', fn (Builder $query, string $id) => $query->where('pallet_movement.warehouse_id', $id))
            ->when($filters['type'] ?? '', fn (Builder $query, string $type) => $query->where('pallet_movement.movement_type', $type))
            ->when($filters['storage'] ?? '', fn (Builder $query, string $status) => $query->where('pallet_movement.storage_status', $status))
            ->when($filters['dates'] ?? null, fn (Builder $query, DateRange $dates) => $dates->whereDay($query, 'pallet_movement.movement_date'))
            ->select(['pallet_movement.*', 'customer.name as customer_name', 'warehouse.name as warehouse_name', 'app_user.full_name as creator_name'])
            ->selectSub(PalletLedgerService::references('pallet_movement'), 'doc_no')
            ->orderByDesc('pallet_movement.movement_date')
            ->orderByDesc('pallet_movement.id')
            ->paginate($perPage, page: $page)
            ->through(fn (PalletMovement $row) => [
                'id' => (string) $row->id,
                'date' => $row->movement_date,
                'type' => $row->movement_type,
                'reference' => $row->getAttribute('doc_no') === null ? $row->external_doc_no : (string) $row->getAttribute('doc_no'),
                'customer' => (string) $row->getAttribute('customer_name'),
                'warehouse' => (string) $row->getAttribute('warehouse_name'),
                'storage_status' => (string) StorageStatuses::name($row->storage_status),
                'pallets' => self::signed($row->effect()),
                'boxes' => self::signed($row->type()->isIn() ? $row->loose_boxes : -$row->loose_boxes),
                'created_by' => (string) $row->getAttribute('creator_name'),
            ]);
    }

    /**
     * A movement the user may see, with everything its page shows; null if
     * there is none (or it was deleted).
     *
     * @return array{model: PalletMovement, title: string, reference: string|null, summary: list<array<string, mixed>>, notice: string|null, activity: list<array<string, mixed>>}|null
     */
    public static function find(string $id): ?array
    {
        $movement = PalletMovement::query()->active()->whereKey($id)->first();

        if ($movement === null) {
            return null;
        }

        $names = DB::table('pallet_movement as m')
            ->join('customer as c', 'c.id', '=', 'm.customer_id')
            ->join('warehouse as w', 'w.id', '=', 'm.warehouse_id')
            ->join('app_user as u', 'u.id', '=', 'm.created_by')
            ->leftJoin('warehouse as o', 'o.id', '=', 'm.other_warehouse_id')
            ->where('m.id', $movement->id)
            ->first(['c.name as customer', 'w.name as warehouse', 'o.name as other', 'u.full_name as created_by', 'm.created_at']);
        // A Delivery note also names the Order it came from.
        $linked = DB::table('pallet_movement_operation as po')
            ->join('stock_transaction as pt', 'pt.id', '=', 'po.transaction_id')
            ->leftJoin('stock_draft as pd', fn ($join) => $join->on('pd.id', '=', 'pt.draft_id')->where('pt.transaction_type', '=', 'OUT'))
            ->where('po.movement_id', $movement->id)
            ->orderBy('po.id')
            ->get(['pt.doc_no', 'pd.doc_no as order_no', 'pd.transaction_type as order_type']);
        $operations = $linked->map(fn ($row) => (string) $row->doc_no)->all();
        $orders = $linked->mapWithKeys(fn ($row) => [(string) $row->doc_no => $row->order_no === null ? null : ['reference' => (string) $row->order_no, 'type' => (string) $row->order_type]])->all();
        $reference = $operations === [] ? $movement->external_doc_no : implode(', ', $operations);
        $type = $movement->type();

        return [
            'model' => $movement,
            'title' => self::typeLabel($type->code).' · '.($reference ?? $names->customer),
            'reference' => $reference,
            'summary' => self::summary($movement, $names, $operations, $orders),
            'notice' => $type->linksTransfer() && $operations !== []
                ? TransferMatch::notice($movement->transactionIds(), $movement->storage_status, $type->isIn(), $movement->pallets, (string) $movement->id)
                : null,
            'activity' => self::activity((string) $movement->id),
        ];
    }

    /**
     * @param  list<string>  $operations  numbers of its operations
     * @param  array<string, array{reference: string, type: string}|null>  $orders  a Delivery note's Order, by the note's number
     * @return list<array<string, mixed>>
     */
    private static function summary(PalletMovement $movement, object $names, array $operations, array $orders = []): array
    {
        $type = $movement->type();
        $count = fn (int $value) => $value === 0 ? null : Format::qty($value);
        $operation = self::look($type->code);

        return [
            ['label' => __('tracker.fields.customer'), 'value' => $names->customer],
            ['label' => __('tracker.fields.warehouse'), 'value' => $names->warehouse],
            ['label' => __('tracker.fields.storage_status'), 'value' => StorageStatuses::name($movement->storage_status)],
            ['label' => __('tracker.fields.date'), 'value' => Format::date($movement->movement_date)],
            // One line per operation, each a link to it; a Delivery note's Order beside it.
            ...array_map(fn (string $reference) => ['label' => __('tracker.fields.document'), 'value' => $reference, 'ltr' => true,
                'url' => Gate::allows($operation->viewGate()) ? $operation->route('show', $reference) : null,
                'extra' => ($orders[$reference] ?? null) === null ? null : self::orderRow($orders[$reference])], $operations),
            ['label' => __('tracker.fields.document'), 'value' => $operations === [] ? $movement->external_doc_no : null, 'ltr' => true],
            ['label' => __($type->isIn() ? 'tracker.fields.from_warehouse' : 'tracker.fields.to_warehouse'), 'value' => $names->other],
            ['label' => __('tracker.fields.pallets'), 'value' => self::signed($movement->effect()), 'ltr' => true],
            ['label' => __('tracker.adjustment.system'), 'value' => $movement->system_pallets === null ? null : Format::qty($movement->system_pallets)],
            ['label' => __('tracker.fields.counted'), 'value' => $movement->counted_pallets === null ? null : Format::qty($movement->counted_pallets)],
            ['label' => __('tracker.fields.loose_boxes'), 'value' => $count($movement->loose_boxes)],
            ['label' => __('tracker.fields.pieces'), 'value' => $count($movement->pieces)],
            ['label' => __('tracker.fields.cbm'), 'value' => $movement->cbm === null ? null : (string) (float) $movement->cbm, 'ltr' => true],
            ['label' => __('tracker.fields.pallets_wrapped'), 'value' => $count($movement->pallets_wrapped)],
            ['label' => __('tracker.fields.handled_pallets'), 'value' => $count($movement->handled_pallets)],
            ['label' => __('tracker.fields.overtime'), 'value' => $count($movement->overtime)],
            ['label' => __('tracker.fields.reason'), 'value' => $movement->reason_code === null ? null : __('tracker.reasons.'.$movement->reason_code)],
            ['label' => __('tracker.fields.remarks'), 'value' => $movement->remarks],
            ['label' => __('tracker.fields.created_by'), 'value' => $names->created_by],
            ['label' => __('tracker.fields.created_on'), 'value' => Format::dateTime(CarbonImmutable::parse($names->created_at)->setTimezone(CompanyTime::zone()))],
        ];
    }

    /**
     * "from order ORD-…", a link for who may open Orders.
     *
     * @param  array{reference: string, type: string}  $order
     * @return array<string, mixed>
     */
    private static function orderRow(array $order): array
    {
        $known = isset(DraftTypes::all()[$order['type']]);

        return ['label' => __('tracker.fields.from_order'), 'value' => $order['reference'],
            'url' => $known && Gate::allows('drafts.'.strtolower($order['type']).'.open') ? DraftTypes::get($order['type'])->route('show', $order['reference']) : null];
    }

    /**
     * @return list<array{event: string, by: string, at: CarbonImmutable, state: string, reason: string|null}>
     */
    private static function activity(string $id): array
    {
        return DB::table('audit_log as a')
            ->leftJoin('app_user as u', 'u.id', '=', 'a.user_id')
            ->where('a.entity', 'pallet_movement')
            ->where('a.entity_id', $id)
            ->orderBy('a.id')
            ->get(['a.action', 'a.created_at', 'u.full_name'])
            ->map(fn ($entry) => [
                'event' => $entry->action === 'CREATE' ? 'created' : 'edited',
                'by' => (string) $entry->full_name,
                'at' => CarbonImmutable::parse($entry->created_at)->setTimezone(CompanyTime::zone()),
                'state' => 'done',
                'reason' => null,
            ])
            ->values()
            ->all();
    }
}
