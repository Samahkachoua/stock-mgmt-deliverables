<?php

namespace App\Support\Pallets;

use App\Models\PalletMovement;
use App\Models\PalletMovementType;
use App\Models\StockTransaction;
use App\Support\CompanyTime;
use App\Support\Ids;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The operations a daily tracker movement may link (rule 9: picked, never
 * typed; several may be ticked together): of the movement's customer, of its type's kind (Receipt, Delivery
 * note, Transfer), in a status the type allows, on the warehouse's side (a
 * Transfer In: its To warehouse), and without a movement of that type,
 * warehouse and storage status yet.
 *
 * @phpstan-type DocumentRow array{id: string, reference: string, date: string, status: string, other_warehouse_id: string|null}
 */
final class PalletDocuments
{
    public const LIMIT = 50;

    /**
     * For the form's picker, newest first. Without a search, only those of
     * $date (when given): dated that day, delivered that day (a Delivery note)
     * or received that day (a Transfer). $search matches the number (or the
     * old number) on any day, for an operation entered late.
     *
     * @return list<DocumentRow>
     */
    public static function candidates(PalletMovementType $type, string $customerId, string $warehouseId, string $storageStatus, string $search = '', ?string $exceptMovementId = null, ?CarbonImmutable $date = null): array
    {
        if (! $type->linksDocument() || ! Ids::valid($customerId) || ! Ids::valid($warehouseId)) {
            return [];
        }

        return self::matching($type, $customerId, $warehouseId, $search, $date)
            ->whereNotExists(fn ($taken) => self::takenLinks($taken, $type, $warehouseId, $storageStatus, $exceptMovementId))
            ->orderByDesc('stock_transaction.document_date')
            ->orderByDesc('stock_transaction.id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (StockTransaction $row) => self::row($type, $row))
            ->values()
            ->all();
    }

    /**
     * The operations candidates() leaves out because another movement of this
     * type, warehouse and storage status already counts them (same search or
     * day), with that movement, so the form can say where they went.
     *
     * @return list<array{id: string, reference: string, date: string, movement_id: string, movement_date: string}>
     */
    public static function linked(PalletMovementType $type, string $customerId, string $warehouseId, string $storageStatus, string $search = '', ?string $exceptMovementId = null, ?CarbonImmutable $date = null): array
    {
        if (! $type->linksDocument() || ! Ids::valid($customerId) || ! Ids::valid($warehouseId)) {
            return [];
        }

        return self::matching($type, $customerId, $warehouseId, $search, $date)
            ->join('pallet_movement_operation as po', fn ($join) => self::takenLinks($join->on('po.transaction_id', '=', 'stock_transaction.id'), $type, $warehouseId, $storageStatus, $exceptMovementId))
            ->join('pallet_movement as pm', 'pm.id', '=', 'po.movement_id')
            ->addSelect(['po.movement_id', 'pm.movement_date'])
            ->orderByDesc('stock_transaction.document_date')
            ->orderByDesc('stock_transaction.id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (StockTransaction $row) => [
                'id' => (string) $row->id,
                'reference' => (string) $row->doc_no,
                'date' => substr((string) $row->getRawOriginal('document_date'), 0, 10),
                'movement_id' => (string) $row->getAttribute('movement_id'),
                'movement_date' => substr((string) $row->getAttribute('movement_date'), 0, 10),
            ])
            ->values()
            ->all();
    }

    /**
     * The operation $transactionId when a movement of $type may link it
     * (customer, warehouse side, status), else null. Taken or not is
     * takenBy()'s business.
     *
     * @return DocumentRow|null
     */
    public static function find(PalletMovementType $type, string $customerId, string $warehouseId, ?string $transactionId): ?array
    {
        if (! $type->linksDocument() || ! Ids::valid($transactionId) || ! Ids::valid($customerId) || ! Ids::valid($warehouseId)) {
            return null;
        }

        $row = self::query($type, $customerId, $warehouseId)->where('stock_transaction.id', $transactionId)->first();

        return $row === null ? null : self::row($type, $row);
    }

    /** The movement that already links it for this type, warehouse and storage status. */
    public static function takenBy(string $transactionId, PalletMovementType $type, string $warehouseId, string $storageStatus, ?string $exceptMovementId = null): ?PalletMovement
    {
        return PalletMovement::query()
            ->withoutGlobalScopes()
            ->active()
            ->whereIn('id', DB::table('pallet_movement_operation')
                ->where('transaction_id', $transactionId)
                ->where('movement_type', $type->code)
                ->where('warehouse_id', $warehouseId)
                ->where('storage_status', $storageStatus)
                ->where('active', true)
                ->select('movement_id'))
            ->when($exceptMovementId !== null, fn (Builder $query) => $query->where('id', '<>', $exceptMovementId))
            ->first();
    }

    /**
     * Of the movement's kind, customer and warehouse side, matching the search
     * (any day) or, without one, of $date.
     *
     * @return Builder<StockTransaction>
     */
    private static function matching(PalletMovementType $type, string $customerId, string $warehouseId, string $search, ?CarbonImmutable $date): Builder
    {
        $search = trim($search);

        return self::query($type, $customerId, $warehouseId)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('stock_transaction.doc_no', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('stock_transaction.old_doc_no', 'ilike', '%'.addcslashes($search, '%_\\').'%')))
            ->when($search === '' && $date !== null, fn (Builder $query) => self::onDay($query, $date));
    }

    /**
     * Narrows pallet_movement_operation "po" (a subquery or a join) to the
     * live links of this type, warehouse and storage status.
     *
     * @template T of \Illuminate\Database\Query\Builder
     *
     * @param  T  $links
     * @return T
     */
    private static function takenLinks($links, PalletMovementType $type, string $warehouseId, string $storageStatus, ?string $exceptMovementId)
    {
        if ($links instanceof JoinClause) {
            $links->where('po.movement_type', '=', $type->code);
        } else {
            $links->from('pallet_movement_operation as po')
                ->whereColumn('po.transaction_id', 'stock_transaction.id')
                ->where('po.movement_type', $type->code);
        }

        $links->where('po.warehouse_id', '=', $warehouseId)
            ->where('po.storage_status', '=', $storageStatus)
            ->where('po.active', '=', true);

        if ($exceptMovementId !== null) {
            $links->where('po.movement_id', '<>', $exceptMovementId);
        }

        return $links;
    }

    /**
     * Operations of one day: their own date, or the day (company time zone)
     * they were delivered or received.
     *
     * @param  Builder<StockTransaction>  $query
     */
    private static function onDay(Builder $query, CarbonImmutable $date): void
    {
        $day = $date->toDateString();
        $zone = CompanyTime::zone();

        $query->where(fn (Builder $on) => $on
            ->whereDate('stock_transaction.document_date', $day)
            ->orWhereRaw('(stock_transaction.delivered_at AT TIME ZONE ?)::date = ?', [$zone, $day])
            ->orWhereRaw('(stock_transaction.received_at AT TIME ZONE ?)::date = ?', [$zone, $day]));
    }

    /**
     * @return Builder<StockTransaction>
     */
    private static function query(PalletMovementType $type, string $customerId, string $warehouseId): Builder
    {
        return StockTransaction::query()
            ->where('stock_transaction.transaction_type', $type->document_type)
            ->where('stock_transaction.customer_id', $customerId)
            ->where($type->atDestination() ? 'stock_transaction.to_warehouse_id' : 'stock_transaction.warehouse_id', $warehouseId)
            ->whereIn('stock_transaction.status', $type->statuses())
            ->select([
                'stock_transaction.id', 'stock_transaction.doc_no', 'stock_transaction.document_date', 'stock_transaction.status',
                'stock_transaction.warehouse_id', 'stock_transaction.to_warehouse_id',
            ]);
    }

    /**
     * @return DocumentRow
     */
    private static function row(PalletMovementType $type, StockTransaction $row): array
    {
        $other = null;

        if ($type->linksTransfer()) {
            $other = $type->isIn() ? $row->warehouse_id : $row->to_warehouse_id;
        }

        return [
            'id' => (string) $row->id,
            'reference' => (string) $row->doc_no,
            'date' => substr((string) $row->getRawOriginal('document_date'), 0, 10),
            'status' => (string) $row->status,
            'other_warehouse_id' => $other === null ? null : (string) $other,
        ];
    }
}
