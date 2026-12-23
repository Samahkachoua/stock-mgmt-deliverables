<?php

namespace App\Support\Transactions;

use App\Models\Product;
use App\Models\StockTransaction;
use App\Services\Stock\PostingService;
use App\Services\Stock\UnitConverter;
use App\Support\Batches;
use App\Support\CompanyTime;
use App\Support\DateRange;
use App\Support\Drafts\DraftTypes;
use App\Support\Format;
use App\Support\QuantityTotals;
use App\Support\StorageStatuses;
use App\Support\Trips\TripNotes;
use App\Support\Trips\Trips;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Documents for the list and details pages.
 *
 * Reads go through StockTransaction, so the warehouse scope (user_warehouse)
 * and the customer scope (customer portal users) always apply.
 *
 * @phpstan-type ListRow array{id: string, reference: string, date: CarbonImmutable, delivered: CarbonImmutable|null, customer_id: string|null, customer: string, status: string, created_by: string, items: int, short: bool, reason: string|null, draft: string|null, branch: string|null, total: string|null, from: string, to_warehouse: string|null, incoming: bool}
 */
final class Documents
{
    /**
     * A reference in a URL: DN-ACME-2026-000045, or the old DN-2026-000123
     * (before per-customer numbers; such links are sent on to the new number).
     */
    public const REFERENCE = '[A-Z]+-(?:[A-Z0-9-]+-)?\d{4}-\d+';

    /**
     * One page of a type's documents in one or more warehouses, newest first.
     * Transfers appear in both their source and destination warehouse;
     * `direction` (incoming / outgoing) narrows that down.
     *
     * Approvers see documents waiting for approval first (`pending_first`).
     *
     * @param  list<string>  $warehouseIds  the warehouse filter: one, or all of the user's
     * @param  array{search?: string, customer?: string, branch?: string, status?: string, dates?: DateRange, delivered?: DateRange, direction?: string, pending_first?: bool}  $filters
     * @return LengthAwarePaginator<int, ListRow>
     */
    public static function page(TypeUi $type, array $warehouseIds, array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $query = self::filtered($type, $warehouseIds, $filters)
            ->select([
                'stock_transaction.*',
                'customer.name as customer_name',
                'app_user.full_name as creator_name',
                'from_warehouse.name as from_name',
                'to_warehouse.name as to_name',
            ])
            ->when($type->hasListColumn('draft'), fn ($query) => $query->addSelect('draft.doc_no as draft_reference'))
            ->when($type->hasListColumn('branch'), fn ($query) => $query->addSelect('branch.name as branch_name'))
            ->selectSub(DB::table('stock_transaction_line')->selectRaw('count(*)')->whereColumn('transaction_id', 'stock_transaction.id'), 'line_count')
            ->when($type->hasListColumn('total'), fn ($query) => $query->selectSub(
                QuantityTotals::perDocument('stock_transaction_line', 'transaction_id', 'stock_transaction.id', QuantityTotals::DELIVERED_OR_ORDERED),
                'qty_total'))
            // Delivery notes: delivered with a difference (some line short or replaced).
            ->when($type->deliverySteps(), fn ($query) => $query->selectSub(DB::table('stock_transaction_line')->selectRaw('count(*) > 0')->whereColumn('transaction_id', 'stock_transaction.id')->whereNotNull('shortage_reason'), 'short'))
            ->when($filters['pending_first'] ?? false, fn ($query) => $query->orderByRaw("(stock_transaction.status = 'PENDING_APPROVAL') DESC"))
            ->orderByDesc('stock_transaction.document_date')
            ->orderByDesc('stock_transaction.created_at')
            // Unique last key: rows never repeat or go missing between pages.
            ->orderByDesc('stock_transaction.id');

        return $query->paginate($perPage, page: $page)->through(fn (StockTransaction $row) => [
            'id' => $row->id,
            'reference' => $row->doc_no,
            'date' => CarbonImmutable::parse($row->getAttribute('document_date')),
            // The day its stock left (Delivery notes), in the company's time zone.
            'delivered' => $type->hasListColumn('delivered') && $row->getAttribute('delivered_at') !== null
                ? CarbonImmutable::parse($row->getAttribute('delivered_at'))->setTimezone(CompanyTime::zone())
                : null,
            'customer_id' => $row->customer_id,
            'customer' => (string) $row->getAttribute('customer_name'),
            'status' => $row->status,
            'created_by' => (string) $row->getAttribute('creator_name'),
            'items' => (int) $row->getAttribute('line_count'),
            'short' => (bool) $row->getAttribute('short'),
            // Only for types whose list shows the column.
            'reason' => $type->hasListColumn('reason') ? $row->reason_code : null,
            'draft' => $type->hasListColumn('draft') && $row->getAttribute('draft_reference') !== null ? (string) $row->getAttribute('draft_reference') : null,
            // The customer branch of the draft it was confirmed from; null for older documents.
            'branch' => $type->hasListColumn('branch') && $row->getAttribute('branch_name') !== null ? (string) $row->getAttribute('branch_name') : null,
            'total' => QuantityTotals::format($row->getAttribute('qty_total')),
            'from' => (string) $row->getAttribute('from_name'),
            // Only transfers have a destination.
            'to_warehouse' => $row->getAttribute('to_name') === null ? null : (string) $row->getAttribute('to_name'),
            // Arriving in the filtered warehouse(s) from elsewhere.
            'incoming' => in_array($row->to_warehouse_id, $warehouseIds, true) && ! in_array($row->warehouse_id, $warehouseIds, true),
        ]);
    }

    /**
     * The list footer: the total quantity of every document matching the
     * filters (all pages), "1,240 Piece"; null when the type has no total
     * column or nothing matches.
     *
     * @param  list<string>  $warehouseIds
     * @param  array{search?: string, customer?: string, branch?: string, status?: string, dates?: DateRange, delivered?: DateRange, direction?: string}  $filters
     */
    public static function total(TypeUi $type, array $warehouseIds, array $filters): ?string
    {
        if (! $type->hasListColumn('total')) {
            return null;
        }

        return QuantityTotals::ofDocuments('stock_transaction_line', 'transaction_id',
            self::filtered($type, $warehouseIds, $filters)->select('stock_transaction.id')->toBase(),
            QuantityTotals::DELIVERED_OR_ORDERED);
    }

    /**
     * The status tabs' counts: documents matching every filter but the status,
     * per transaction_status.code (x-status-tabs).
     *
     * @param  list<string>  $warehouseIds
     * @param  array{search?: string, customer?: string, branch?: string, status?: string, dates?: DateRange, delivered?: DateRange, direction?: string}  $filters
     * @return array<string, int>
     */
    public static function statusCounts(TypeUi $type, array $warehouseIds, array $filters): array
    {
        return self::filtered($type, $warehouseIds, ['status' => ''] + $filters)
            ->toBase()
            ->groupBy('stock_transaction.status')
            ->selectRaw('stock_transaction.status, count(*) as total')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * The documents the list shows, before columns and order: type, warehouses,
     * search, customer, status and dates. Shared by the page and its total.
     *
     * @param  list<string>  $warehouseIds
     * @param  array{search?: string, customer?: string, branch?: string, status?: string, dates?: DateRange, delivered?: DateRange, direction?: string}  $filters
     * @return Builder<StockTransaction>
     */
    private static function filtered(TypeUi $type, array $warehouseIds, array $filters): Builder
    {
        $search = mb_strtolower(trim($filters['search'] ?? ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        return StockTransaction::query()
            ->join('customer', 'customer.id', '=', 'stock_transaction.customer_id')
            ->join('app_user', 'app_user.id', '=', 'stock_transaction.created_by')
            ->join('warehouse as from_warehouse', 'from_warehouse.id', '=', 'stock_transaction.warehouse_id')
            ->leftJoin('warehouse as to_warehouse', 'to_warehouse.id', '=', 'stock_transaction.to_warehouse_id')
            ->when($type->hasListColumn('draft'), fn ($query) => $query->leftJoin('stock_draft as draft', 'draft.id', '=', 'stock_transaction.draft_id'))
            ->when($type->hasListColumn('branch'), fn ($query) => $query->leftJoin('customer_branch as branch', 'branch.id', '=', 'stock_transaction.customer_branch_id'))
            ->where('stock_transaction.transaction_type', $type->code)
            ->where(fn ($query) => match ($type->dispatchReceive() ? ($filters['direction'] ?? '') : 'outgoing') {
                'incoming' => $query->whereIn('stock_transaction.to_warehouse_id', $warehouseIds),
                'outgoing' => $query->whereIn('stock_transaction.warehouse_id', $warehouseIds),
                default => $query->whereIn('stock_transaction.warehouse_id', $warehouseIds)->orWhereIn('stock_transaction.to_warehouse_id', $warehouseIds),
            })
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereRaw('lower(stock_transaction.doc_no) like ?', [$like])
                ->orWhereRaw('lower(stock_transaction.old_doc_no) like ?', [$like])
                ->orWhereRaw('lower(customer.name) like ?', [$like])
                ->when($type->hasListColumn('draft'), fn ($query) => $query->orWhereRaw('lower(draft.doc_no) like ?', [$like]))
                ->when($type->hasListColumn('branch'), fn ($query) => $query->orWhereRaw('lower(branch.name) like ?', [$like]))))
            ->when($filters['customer'] ?? '', fn ($query, string $customer) => $query->where('stock_transaction.customer_id', $customer))
            ->when($filters['branch'] ?? '', fn ($query, string $branch) => $query->where('stock_transaction.customer_branch_id', $branch))
            ->when($filters['status'] ?? '', fn ($query, string $status) => $query->where('stock_transaction.status', $status))
            // The document's own date (the Date column), both days included.
            ->when($filters['dates'] ?? null, fn ($query, DateRange $dates) => $dates->whereDay($query, 'stock_transaction.document_date'))
            // Delivery notes: the day the stock left (the Delivered on column), in the company time zone.
            ->when($type->hasListColumn('delivered') ? ($filters['delivered'] ?? null) : null,
                fn ($query, DateRange $delivered) => $delivered->whereInstant($query, 'stock_transaction.delivered_at', CompanyTime::zone()));
    }

    /**
     * The header facts of a document (from find()), as the details page and its
     * print view show them. Empty values are skipped by x-transaction-summary.
     * The print leaves out the bookkeeping rows (from draft, created by / on),
     * except a delivery note's Order.
     * `key` / `icon` are for the print header (x-print-summary): the customer
     * large, the rows with an icon beside it, the rest below.
     *
     * @param  array<string, mixed>  $document
     * @return list<array{label: string, value: mixed}>
     */
    public static function summary(TypeUi $ui, array $document, bool $print = false): array
    {
        $decision = $document['decision'];

        return [
            ['label' => __('transactions.details.customer'), 'value' => $document['customer'], 'key' => 'customer'],
            // Delivery notes only (the Order's branch); a receipt has none, even one confirmed from an older draft that had one.
            ['label' => __('transactions.details.branch'), 'value' => $ui->hasListColumn('branch') ? ($document['branch'] ?? null) : null, 'icon' => 'location_on'],
            ...match (true) {
                // Printed as one "From → To" row.
                $ui->requiresDestination() && $print => [[
                    'label' => __('transactions.details.warehouse'),
                    'value' => __('print.from_to', ['from' => $document['warehouse'], 'to' => $document['to_warehouse']]),
                    'icon' => 'warehouse',
                ]],
                $ui->requiresDestination() => [
                    ['label' => __('transactions.details.from_warehouse'), 'value' => $document['warehouse']],
                    ['label' => __('transactions.details.to_warehouse'), 'value' => $document['to_warehouse']],
                ],
                default => [['label' => __('transactions.details.warehouse'), 'value' => $document['warehouse'], 'icon' => 'warehouse']],
            },
            // A Delivery note's only date is the Order's delivery date: say so.
            ['label' => __($ui->deliverySteps() ? 'deliveries.details.delivery_date' : 'transactions.details.date'), 'value' => Format::date($document['date']), 'icon' => 'calendar_today'],
            // A printed delivery note names the Order it came from, under its own number (on screen: with the bookkeeping rows below).
            ...($print && $ui->deliverySteps() ? [['label' => __('transactions.details.from_order'), 'value' => $document['draft'] ?? null, 'ltr' => true, 'key' => 'source']] : []),
            ...($ui->dispatchReceive() && $document['dispatched_at'] ? [['label' => __('transfers.details.dispatched_on'), 'value' => Format::dateTime($document['dispatched_at'])]] : []),
            ...($ui->dispatchReceive() && $document['received_at'] ? [['label' => __('transfers.details.received_on'), 'value' => Format::dateTime($document['received_at'])]] : []),
            // Delivery notes: when it left and arrived (on screen only, not on paper).
            ...(! $print && $ui->deliverySteps() && $document['dispatched_at'] ? [['label' => __('deliveries.details.dispatched_on'), 'value' => Format::dateTime($document['dispatched_at'])]] : []),
            ...(! $print && $ui->deliverySteps() && $document['delivered_at'] ? [['label' => __('deliveries.details.delivered_on'), 'value' => Format::dateTime($document['delivered_at'])]] : []),
            ...($ui->hasHeaderField('reason') && $document['reason'] ? [['label' => __('transactions.details.reason'), 'value' => __('transactions.reasons.'.$document['reason'])]] : []),
            ...($decision ? [['label' => __($decision['approved'] ? 'stock.approval.approved_by' : 'stock.approval.rejected_by'), 'value' => $decision['by']]] : []),
            ...($decision['reason'] ?? null ? [['label' => __('stock.approval.rejection_reason'), 'value' => $decision['reason']]] : []),
            ['label' => __('transactions.details.reference_note'), 'value' => $document['note']],
            // The number it had before `operations:renumber` (on older papers).
            ['label' => __('transactions.details.previous_no'), 'value' => $document['old_reference'] ?? null, 'ltr' => true],
            ...($print ? [] : [
                ['label' => __('transactions.details.from_order'), 'value' => $document['draft'] ?? null, 'ltr' => true, 'url' => $document['draft_url'] ?? null],
                // Delivery notes and Transfers: the trip carrying it (Outbound › Trips), for those who see trips.
                ...($ui->deliverySteps() || $ui->dispatchReceive() ? self::tripRow((string) $document['id']) : []),
                ['label' => __('transactions.details.created_by'), 'value' => $document['created_by']],
                ['label' => __('transactions.details.created_on'), 'value' => Format::dateTime($document['created_at'])],
            ]),
        ];
    }

    /**
     * "Trip: TRP-ACME-2026-000003" linking to the trip a Delivery note or
     * Transfer is on;
     * nothing when it is on none or the user may not see trips.
     *
     * @return list<array<string, mixed>>
     */
    private static function tripRow(string $transactionId): array
    {
        if (! Gate::allows('trip.view')) {
            return [];
        }

        $trip = TripNotes::tripOf($transactionId);

        return $trip === null ? [] : [[
            'label' => __('trips.on_trip'),
            'value' => $trip['reference'],
            'ltr' => true,
            'url' => Trips::route('show', $trip['reference']),
        ]];
    }

    /**
     * The current number of a document the user may see, found by the number
     * it had before `operations:renumber`; null if there is none.
     */
    public static function renamed(TypeUi $type, string $reference): ?string
    {
        $current = StockTransaction::query()
            ->where('transaction_type', $type->code)
            ->where('old_doc_no', $reference)
            ->value('doc_no');

        return is_string($current) ? $current : null;
    }

    /**
     * A document with its lines and activity, or null if it doesn't exist or the
     * user may not see it.
     *
     * @return array<string, mixed>|null
     */
    public static function find(TypeUi $type, string $reference): ?array
    {
        $transaction = StockTransaction::query()
            ->where('transaction_type', $type->code)
            ->where('doc_no', $reference)
            ->first();

        if ($transaction === null) {
            return null;
        }

        $header = DB::table('stock_transaction as t')
            ->join('customer as c', 'c.id', '=', 't.customer_id')
            ->join('warehouse as w', 'w.id', '=', 't.warehouse_id')
            ->leftJoin('warehouse as tw', 'tw.id', '=', 't.to_warehouse_id')
            ->join('app_user as u', 'u.id', '=', 't.created_by')
            ->leftJoin('customer_branch as b', 'b.id', '=', 't.customer_branch_id')
            ->leftJoin('stock_draft as d', 'd.id', '=', 't.draft_id')
            ->where('t.id', $transaction->id)
            ->first(['t.*', 'c.name as customer_name', 'w.name as warehouse_name', 'tw.name as to_warehouse_name', 'u.full_name as creator_name',
                'b.name as branch_name', 'd.doc_no as draft_reference', 'd.transaction_type as draft_type']);

        $lines = self::lines($transaction->id);

        return [
            'id' => $header->id,
            'reference' => $header->doc_no,
            'old_reference' => $header->old_doc_no,
            'date' => CarbonImmutable::parse($header->document_date),
            'customer_id' => $header->customer_id,
            'customer' => $header->customer_name,
            'warehouse_id' => $header->warehouse_id,
            'warehouse' => $header->warehouse_name,
            'status' => $header->status,
            'created_by' => $header->creator_name,
            'created_at' => CarbonImmutable::parse($header->created_at)->setTimezone(CompanyTime::zone()),
            'posted_at' => $header->posted_at ? CarbonImmutable::parse($header->posted_at)->setTimezone(CompanyTime::zone()) : null,
            'note' => $header->reference_note,
            'reason' => $header->reason_code,
            'to_warehouse_id' => $header->to_warehouse_id,
            'to_warehouse' => $header->to_warehouse_name,
            'dispatched_at' => $header->dispatched_at ? CarbonImmutable::parse($header->dispatched_at)->setTimezone(CompanyTime::zone()) : null,
            'received_at' => $header->received_at ? CarbonImmutable::parse($header->received_at)->setTimezone(CompanyTime::zone()) : null,
            'delivered_at' => $header->delivered_at ? CarbonImmutable::parse($header->delivered_at)->setTimezone(CompanyTime::zone()) : null,
            // Created by confirming a draft: its branch and the draft itself.
            'branch' => $header->branch_name,
            'draft' => $header->draft_reference,
            'draft_url' => $header->draft_reference === null || ! isset(DraftTypes::all()[$header->draft_type])
                ? null
                : DraftTypes::get($header->draft_type)->route('show', $header->draft_reference),
            'lines' => $lines,
            'items' => count($lines),
            'total' => array_sum(array_column($lines, 'base_qty')),
            'activity' => self::activity($header->id, CompanyTime::zone()),
            'decision' => self::decision($header->id),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function lines(string $transactionId): array
    {
        $rows = DB::table('stock_transaction_line as l')
            ->join('unit as u', 'u.id', '=', 'l.unit_id')
            ->where('l.transaction_id', $transactionId)
            ->orderBy('l.line_no')
            ->get(['l.id', 'l.product_id', 'l.qty_entered', 'l.qty_base', 'l.qty_received', 'l.shortage_reason', 'l.replaces_line_id', 'l.qty_system', 'l.qty_counted', 'u.code as unit', 'l.expiry_date', 'l.batch_no']);

        $products = Product::withoutGlobalScopes()->with(['baseUnit', 'units.unit'])->findMany($rows->pluck('product_id')->unique())->keyBy('id');
        $productOfLine = $rows->pluck('product_id', 'id');

        // Which lots (expiry date + batch) each line took stock from (a delivery note line may use several).
        $allocations = DB::table('stock_movement')
            ->where('transaction_id', $transactionId)
            ->whereIn('line_id', $rows->pluck('id'))
            ->where('direction', 'OUT')
            ->whereNotNull('expiry_date')
            ->orderBy('expiry_date')
            ->orderByRaw("COALESCE(batch_no, '')")
            ->get(['line_id', 'qty_base', 'expiry_date', 'batch_no'])
            ->groupBy('line_id');

        $serials = DB::table('stock_transaction_line_serial as ls')
            ->join('serial_number as s', 's.id', '=', 'ls.serial_id')
            ->whereIn('ls.line_id', $rows->pluck('id'))
            ->orderBy('s.serial_no')
            ->get(['ls.line_id', 's.serial_no'])
            ->groupBy('line_id');

        return $rows->map(function ($row) use ($products, $allocations, $serials, $productOfLine) {
            $product = $products[$row->product_id];
            $converter = UnitConverter::forProduct($product);
            $details = [];

            if ($product->is_service) {
                $details[] = __('transactions.form.service_hint');
            }

            if (($taken = $allocations->get($row->id)) && $taken->count() > 0 && $row->expiry_date === null) {
                $details[] = __('transactions.details.from_expiries', [
                    'dates' => $taken->map(fn ($m) => __('transactions.details.expiry_qty', ['date' => Batches::text($m->expiry_date, $m->batch_no), 'qty' => Format::qtyUnit($m->qty_base, $converter->base())]))->implode(', '),
                ]);
            }

            if ($lineSerials = $serials->get($row->id)) {
                $details[] = __('transactions.details.serials', ['serials' => $lineSerials->pluck('serial_no')->implode(', ')]);
            }

            // Transfers: what arrived, in the unit the line was sent in (null while In transit).
            $received = $row->qty_received === null ? null : $converter->fromBase($row->qty_received, $row->unit);

            if ($row->shortage_reason !== null) {
                // Delivery note lines delivered short have their own reasons.
                $delivery = in_array($row->shortage_reason, PostingService::DELIVERY_REASONS, true);
                $details[] = __($delivery ? 'deliveries.details.short' : 'transfers.details.shortage', [
                    'qty' => $converter->breakdown((float) $row->qty_base - (float) $row->qty_received, [$row->unit]),
                    'reason' => __(($delivery ? 'deliveries.reasons.' : 'transfers.reasons.').$row->shortage_reason),
                ]);
            }

            if ($row->replaces_line_id !== null && ($replaced = $products[$productOfLine[$row->replaces_line_id] ?? ''] ?? null)) {
                $details[] = __('deliveries.details.instead_of', ['item' => $replaced->name()]);
            }

            // Adjustments: what was counted, against what the system had, in the line's unit.
            $counted = $row->qty_counted === null ? null : $converter->fromBase($row->qty_counted, $row->unit);

            return [
                'id' => $row->id,
                'code' => $product->sku,
                'name' => $product->name(),
                'storage' => StorageStatuses::label($product->storage_status),
                // The code itself (or null), for splitting a Delivery note by storage (DeliveryNotePdf).
                'storage_code' => $product->storage_status,
                'unit' => $row->unit,
                'qty' => $counted ?? (float) $row->qty_entered,
                'base_qty' => (float) $row->qty_base,
                'base_unit' => $converter->base(),
                'expiry' => $row->expiry_date,
                'batch' => $row->batch_no,
                'received' => $received,
                'shortage_reason' => $row->shortage_reason,
                'serials' => $lineSerials?->pluck('serial_no')->all() ?? [],
                'system' => $row->qty_system === null ? null : $converter->fromBase($row->qty_system, $row->unit),
                'details' => $details,
            ];
        })->values()->all();
    }

    /**
     * What happened to the document, from audit_log, oldest first.
     *
     * @return list<array{event: string, by: string, at: CarbonImmutable, state: string}>
     */
    private static function activity(string $transactionId, string $timezone): array
    {
        $events = [
            'CREATE' => ['created', 'done'],
            'POST' => ['posted', 'success'],
            'DISPATCH' => ['dispatched', 'progress'],
            // A Confirmed Delivery note changed through its Order.
            'UPDATE' => ['edited', 'done'],
            'RECEIVE' => ['received', 'success'],
            'DELIVER' => ['delivered', 'success'],
            'CANCEL' => ['cancelled', 'danger'],
            'SUBMIT' => ['sent_for_approval', 'progress'],
            'APPROVE' => ['approved', 'success'],
            'REJECT' => ['rejected', 'danger'],
        ];

        return DB::table('audit_log as a')
            ->leftJoin('app_user as u', 'u.id', '=', 'a.user_id')
            ->where('a.entity', 'stock_transaction')
            ->where('a.entity_id', $transactionId)
            ->orderBy('a.id')
            ->get(['a.action', 'a.created_at', 'a.after_data', 'u.full_name'])
            ->map(fn ($entry) => [
                'event' => $events[$entry->action][0] ?? 'created',
                'by' => (string) $entry->full_name,
                'at' => CarbonImmutable::parse($entry->created_at)->setTimezone($timezone),
                'state' => $events[$entry->action][1] ?? 'done',
                // Why it was cancelled or rejected.
                'reason' => json_decode((string) $entry->after_data, true)['reason'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Who approved or rejected the document (and why it was rejected), or null
     * while it waits or when it never needed approval.
     *
     * @return array{approved: bool, by: string, reason: string|null}|null
     */
    private static function decision(string $transactionId): ?array
    {
        $approval = DB::table('approval as a')
            ->join('app_user as u', 'u.id', '=', 'a.decided_by')
            ->where('a.transaction_id', $transactionId)
            ->whereNotNull('a.decision')
            ->orderByDesc('a.decided_at')
            ->first(['a.decision', 'a.reason', 'u.full_name']);

        return $approval === null ? null : [
            'approved' => $approval->decision === 'APPROVED',
            'by' => $approval->full_name,
            'reason' => $approval->reason,
        ];
    }
}
