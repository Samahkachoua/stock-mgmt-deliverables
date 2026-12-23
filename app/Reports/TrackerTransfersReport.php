<?php

namespace App\Reports;

use App\Models\StockTransaction;
use App\Models\User;
use App\Support\Format;
use App\Support\Pallets\PalletMovements;
use App\Support\Pallets\TransferMatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Unmatched transfers: transfers in the daily tracker whose Transfer out and
 * Transfer in don't agree for a storage status, because one side isn't
 * recorded yet or the pallets differ. For whoever keeps the tracker, before
 * closing a month. Transfers counted together (one total for several) are one
 * row (TransferMatch::groups()). From the warehouse-scoped transfers, which belong to both
 * warehouses: the receiving one sees what it still has to record.
 */
final class TrackerTransfersReport extends Report
{
    public function key(): string
    {
        return 'tracker-transfers';
    }

    public function icon(): string
    {
        return 'swap_horiz';
    }

    public function group(): string
    {
        return 'tracker';
    }

    public function filters(): array
    {
        return [
            Filter::search('reports.tracker_transfers.search'),
            ...Filter::dates(),
            Filter::select('problem', 'reports.tracker_transfers.problem', [
                '' => 'reports.tracker_transfers.all_problems',
                TransferMatch::IN_MISSING => 'reports.tracker_transfers.in_missing',
                TransferMatch::OUT_MISSING => 'reports.tracker_transfers.out_missing',
                TransferMatch::PALLETS_DIFFER => 'reports.tracker_transfers.pallets_differ',
            ]),
            Filter::warehouse(),
            Filter::customer(),
        ];
    }

    public function columns(): array
    {
        return [
            'reference' => ['label' => 'reports.tracker_transfers.transfer', 'card' => 'title'],
            'from' => ['label' => 'tracker.fields.from_warehouse'],
            'to' => ['label' => 'tracker.fields.to_warehouse'],
            'storage' => ['label' => 'tracker.fields.storage_status'],
            'out_date' => ['label' => 'reports.tracker_transfers.out_date', 'priority' => 2],
            'out' => ['label' => 'reports.tracker_transfers.out', 'align' => 'end'],
            'in_date' => ['label' => 'reports.tracker_transfers.in_date', 'priority' => 2],
            'in' => ['label' => 'reports.tracker_transfers.in', 'align' => 'end'],
            'difference' => ['label' => 'reports.tracker_transfers.difference', 'align' => 'end'],
            'problem' => ['label' => 'reports.tracker_transfers.problem', 'card' => 'badge'],
        ];
    }

    protected function query(array $filters, User $user): Builder
    {
        $warehouses = $this->warehouseIds($filters, $user);
        $search = trim($filters['search']);

        // Either side: a transfer out still waiting for its in counts for the receiving warehouse too.
        $transfers = StockTransaction::query()
            ->where(fn (EloquentBuilder $query) => $query
                ->whereIn('stock_transaction.warehouse_id', $warehouses)
                ->orWhereIn('stock_transaction.to_warehouse_id', $warehouses))
            ->when($filters['customer'] !== '', fn (EloquentBuilder $query) => $query->where('stock_transaction.customer_id', $filters['customer']))
            ->when($search !== '', fn (EloquentBuilder $query) => $query->where(fn (EloquentBuilder $number) => $number
                ->where('stock_transaction.doc_no', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('stock_transaction.old_doc_no', 'ilike', '%'.addcslashes($search, '%_\\').'%')))
            ->select('stock_transaction.id');

        // A group of transfers counted together shares its warehouses: its first transfer names them.
        $sides = TransferMatch::unmatched()
            ->whereRaw('g.transaction_ids && ARRAY('.$transfers->toSql().')', $transfers->getBindings())
            ->selectRaw('COALESCE(g.out_date, g.in_date) AS day, g.transaction_ids[1] AS transaction_id')
            ->selectRaw("(SELECT string_agg(st.doc_no, ', ' ORDER BY st.doc_no) FROM stock_transaction st WHERE st.id = ANY (g.transaction_ids)) AS doc_no");

        return DB::query()->fromSub($sides, 'u')
            ->join('stock_transaction as t', 't.id', '=', 'u.transaction_id')
            ->join('warehouse as fw', 'fw.id', '=', 't.warehouse_id')
            ->join('warehouse as tw', 'tw.id', '=', 't.to_warehouse_id')
            ->tap(fn (Builder $query) => $this->dates($filters)->whereDay($query, 'u.day'))
            ->when($filters['problem'] === TransferMatch::IN_MISSING, fn (Builder $query) => $query->whereNull('u.in_pallets'))
            ->when($filters['problem'] === TransferMatch::OUT_MISSING, fn (Builder $query) => $query->whereNull('u.out_pallets'))
            ->when($filters['problem'] === TransferMatch::PALLETS_DIFFER, fn (Builder $query) => $query->whereNotNull('u.in_pallets')->whereNotNull('u.out_pallets'))
            ->select(['u.*', 't.doc_no as first_doc_no', 't.transaction_type', 'fw.name as from_name', 'tw.name as to_name'])
            // Waiting longest first.
            ->orderBy('u.day')
            ->orderBy('u.group_id')
            ->orderBy('u.storage_status');
    }

    public function row(object $row, array $filters): array
    {
        $missing = fn (?string $value) => $value === null ? '' : $this->numberCell($value);
        $date = fn (?string $day) => $day === null ? '' : ['text' => Format::date(CarbonImmutable::parse($day)), 'nowrap' => true];
        $both = $row->in_pallets !== null && $row->out_pallets !== null;
        $difference = (int) $row->in_pallets - (int) $row->out_pallets;

        return [
            'reference' => $this->referenceCell((string) $row->doc_no),
            'from' => (string) $row->from_name,
            'to' => (string) $row->to_name,
            'storage' => $this->storageCell($row->storage_status),
            'out_date' => $date($row->out_date),
            'out' => $missing($row->out_pallets),
            'in_date' => $date($row->in_date),
            'in' => $missing($row->in_pallets),
            'difference' => ['text' => PalletMovements::signed($difference), 'value' => $difference, 'strong' => true, 'ltr' => true],
            'problem' => [
                'text' => __('reports.tracker_transfers.'.($both ? TransferMatch::PALLETS_DIFFER : ($row->in_pallets === null ? TransferMatch::IN_MISSING : TransferMatch::OUT_MISSING))),
                'tone' => $both ? 'rejected' : 'pending',
            ],
        ];
    }

    public function link(object $row): ?string
    {
        return $this->documentLink((string) $row->transaction_type, (string) $row->first_doc_no);
    }
}
