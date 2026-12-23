<?php

namespace App\Livewire\Pallets;

use App\Livewire\Concerns\DefersRows;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\RemembersListState;
use App\Livewire\Concerns\WithPerPage;
use App\Models\Customer;
use App\Models\PalletMovement;
use App\Models\User;
use App\Support\DateRange;
use App\Support\Ids;
use App\Support\Notify;
use App\Support\Pallets\PalletMovements;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Daily tracker › Movements: the pallet movements of the user's warehouses,
 * newest day first. Filters and page are kept in the session, never in the URL.
 *
 * @phpstan-import-type MovementRow from PalletMovements
 */
#[Layout('components.layouts.app')]
class MovementList extends Component
{
    use DefersRows, ExportsList, RemembersListState, WithoutUrlPagination, WithPagination, WithPerPage;

    public const PER_PAGE = 10;

    /** A warehouse id, or '' for all the user's warehouses. */
    public string $warehouse = '';

    public string $search = '';

    public string $customer = '';

    public string $storage = '';

    public string $type = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        $this->authorize('viewAny', PalletMovement::class);
        $this->warehouse = $this->startWarehouse();
    }

    public function updating(string $property): void
    {
        if (in_array($property, $this->listStateProperties(), true)) {
            $this->resetPage();
        }
    }

    public function updated(string $property): void
    {
        if (! in_array($property, ['dateFrom', 'dateTo'], true)) {
            return;
        }

        $this->{$property} = DateRange::day($this->{$property});

        if ($this->dates()->invalid()) {
            Notify::error(__('feedback.date_order'), on: $this);
        }
    }

    public function resetFilters(): void
    {
        $this->clearListState();
        $this->warehouse = $this->startWarehouse();
    }

    protected function exportTitle(): string
    {
        return __('tracker.title');
    }

    protected function authorizeExport(): void
    {
        $this->authorize('viewAny', PalletMovement::class);
    }

    protected function listStateKey(): string
    {
        return 'daily-tracker';
    }

    protected function listStateProperties(): array
    {
        return ['warehouse', 'search', 'customer', 'storage', 'type', 'dateFrom', 'dateTo'];
    }

    protected function restoredListState(): void
    {
        $this->dateFrom = DateRange::day($this->dateFrom);
        $this->dateTo = DateRange::day($this->dateTo);
        ['warehouse' => $this->warehouse, 'type' => $this->type, 'storage' => $this->storage] = $this->filters();
    }

    public function render(): View
    {
        return view('livewire.pallets.list', $this->listData())->title($this->exportTitle());
    }

    /**
     * What the list's view shows (OpeningList has a view of its own).
     *
     * @return array<string, mixed>
     */
    protected function listData(): array
    {
        $warehouses = $this->warehouseOptions();

        return [
            'rows' => $this->rowsOnceLoaded(fn () => $this->movements()),
            'warehouses' => count($warehouses) > 1 ? ['' => __('transactions.filters.all_warehouses')] + $warehouses : null,
            'manyWarehouses' => count($warehouses) > 1,
            'customers' => $this->user()->isCustomerUser() ? null : Customer::where('active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'storages' => PalletMovements::storageOptions(),
            'types' => PalletMovements::typeOptions(),
            'dateError' => $this->dates()->invalid(),
            'canCreate' => $this->user()->can('create', PalletMovement::class),
            'canOpen' => $this->user()->can('open', PalletMovement::class),
        ];
    }

    /**
     * @return LengthAwarePaginator<int, MovementRow>
     */
    private function movements(): LengthAwarePaginator
    {
        if ($this->dates()->invalid()) {
            return new LengthAwarePaginator([], 0, $this->rowsPerPage(), 1);
        }

        return $this->pageInRange(fn (int $page) => PalletMovements::page($this->filters(), $this->perPage(), $page));
    }

    /**
     * The filters as used: a value the user can't choose counts as none.
     *
     * @return array{search: string, customer: string, warehouse: string, type: string, storage: string, dates: DateRange}
     */
    protected function filters(): array
    {
        return [
            'search' => $this->search,
            'customer' => Ids::valid($this->customer) ? $this->customer : '',
            'warehouse' => array_key_exists($this->warehouse, $this->warehouseOptions()) ? $this->warehouse : '',
            'type' => array_key_exists($this->type, PalletMovements::typeOptions()) ? $this->type : '',
            'storage' => array_key_exists($this->storage, PalletMovements::storageOptions()) ? $this->storage : '',
            'dates' => $this->dates(),
        ];
    }

    private function dates(): DateRange
    {
        return new DateRange($this->dateFrom, $this->dateTo);
    }

    /** Users with several warehouses start on their default. */
    private function startWarehouse(): string
    {
        return count($this->warehouseOptions()) > 1 ? (string) $this->user()->defaultWarehouseId() : '';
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
