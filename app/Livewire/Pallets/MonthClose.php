<?php

namespace App\Livewire\Pallets;

use App\Livewire\Concerns\ConfirmsActions;
use App\Livewire\Concerns\RemembersListState;
use App\Livewire\Concerns\WithPerPage;
use App\Models\User;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Stock\Exceptions\StockException;
use App\Support\Format;
use App\Support\Notify;
use App\Support\Pallets\PalletMonths;
use App\Support\Pallets\TransferMatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Daily tracker › Month close: a warehouse's months, newest first, with Close
 * on the oldest open one that has ended and Reopen (with a reason) on the
 * latest closed one. Closing asks first and says how many transfers of the
 * month aren't matched; it never blocks on them.
 *
 * @phpstan-import-type MonthRow from PalletMonths
 */
#[Layout('components.layouts.app')]
class MonthClose extends Component
{
    use ConfirmsActions, RemembersListState, WithoutUrlPagination, WithPagination, WithPerPage;

    public const PER_PAGE = 12;

    public string $warehouse = '';

    public function mount(): void
    {
        $this->authorize('pallet.close');
        $this->warehouse = (string) $this->user()->defaultWarehouseId();
    }

    public function updating(string $property): void
    {
        if ($property === 'warehouse') {
            $this->resetPage();
        }
    }

    protected function listStateKey(): string
    {
        return 'daily-tracker.month-close';
    }

    protected function listStateProperties(): array
    {
        return ['warehouse'];
    }

    protected function restoredListState(): void
    {
        if (! array_key_exists($this->warehouse, $this->warehouseOptions())) {
            $this->warehouse = (string) $this->user()->defaultWarehouseId();
        }
    }

    public function askClose(string $month): void
    {
        $this->authorize('pallet.close');
        $row = $this->row($month, 'closable');
        $unmatched = TransferMatch::unmatchedCount($this->warehouse, $row['month']);
        $body = trans_choice('tracker.months.close_body', $row['entries'], ['count' => Format::qty($row['entries'])]);

        $this->askToConfirm(
            'close',
            $this->warehouse.'|'.$month,
            __('tracker.months.close_title', $this->names($row)),
            $unmatched === 0 ? $body : $body.' '.trans_choice('tracker.months.unmatched', $unmatched, ['count' => Format::qty($unmatched)]),
            __('tracker.months.close'),
        );
    }

    public function askReopen(string $month): void
    {
        $this->authorize('pallet.reopen');
        $row = $this->row($month, 'reopenable');

        $this->askToConfirm(
            'reopen',
            $this->warehouse.'|'.$month,
            __('tracker.months.reopen_title', $this->names($row)),
            __('tracker.months.reopen_body'),
            __('tracker.months.reopen'),
            __('tracker.fields.reason'),
        );
    }

    protected function confirmed(string $action, string $id, string $reason): void
    {
        $this->authorize($action === 'close' ? 'pallet.close' : 'pallet.reopen');
        // Both from the question that was asked, whatever is selected by now.
        [$warehouse, $month] = explode('|', $id);
        $month = CarbonImmutable::parse($month);
        $service = app(PalletLedgerService::class);

        try {
            $action === 'close'
                ? $service->closeMonth($warehouse, $month, $this->user())
                : $service->reopenMonth($warehouse, $month, $reason, $this->user());
        } catch (StockException $e) {
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        Notify::success(__($action === 'close' ? 'tracker.feedback.month_closed' : 'tracker.feedback.month_reopened', [
            'month' => Format::month($month),
            'warehouse' => $this->warehouseOptions()[$warehouse],
        ]), on: $this);
    }

    public function render(): View
    {
        $months = $this->months();
        $size = $this->rowsPerPage();
        $page = min(max(1, (int) $this->getPage()), max(1, (int) ceil(count($months) / $size)));

        return view('livewire.pallets.month-close', [
            'rows' => new LengthAwarePaginator(array_slice($months, ($page - 1) * $size, $size), count($months), $size, $page),
            'warehouses' => $this->warehouseOptions(),
            'canReopen' => $this->user()->can('pallet.reopen'),
        ])->title(__('tracker.months.title'));
    }

    /**
     * The month as it is now, if its button is still offered.
     *
     * @param  'closable'|'reopenable'  $action
     * @return MonthRow
     */
    private function row(string $month, string $action): array
    {
        $row = collect($this->months())->first(fn (array $row) => $row['month']->toDateString() === $month && $row[$action]);

        return $row ?? abort(404);
    }

    /**
     * @return list<MonthRow>
     */
    private function months(): array
    {
        return array_key_exists($this->warehouse, $this->warehouseOptions()) ? PalletMonths::of($this->warehouse) : [];
    }

    /**
     * @param  MonthRow  $row
     * @return array{month: string, warehouse: string}
     */
    private function names(array $row): array
    {
        return ['month' => Format::month($row['month']), 'warehouse' => $this->warehouseOptions()[$this->warehouse]];
    }

    /**
     * @return array<string, string>
     */
    private function warehouseOptions(): array
    {
        return $this->user()->assignedWarehouses()->pluck('name', 'id')->all();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
