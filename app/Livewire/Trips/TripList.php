<?php

namespace App\Livewire\Trips;

use App\Livewire\Concerns\DefersRows;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\RemembersListState;
use App\Livewire\Concerns\WithPerPage;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Support\DateRange;
use App\Support\Ids;
use App\Support\Lists\StatusTabs;
use App\Support\Notify;
use App\Support\Trips\Trips;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Outbound › Trips: the trips of the user's warehouses, newest delivery date
 * first. Filters (warehouse, customer, trip type, driver, payment status,
 * delivery dates, search by trip, Delivery note or Transfer number) and page are kept in the session, never
 * in the URL.
 *
 * @phpstan-import-type TripRow from Trips
 */
#[Layout('components.layouts.app')]
class TripList extends Component
{
    use DefersRows, ExportsList, RemembersListState, WithoutUrlPagination, WithPagination, WithPerPage;

    public const PER_PAGE = 10;

    /** A warehouse id, or '' for all the user's warehouses (where the list starts). */
    public string $warehouse = '';

    public string $search = '';

    public string $customer = '';

    /** Trip::DELIVERY / Trip::TRANSFER, or '' for both. */
    public string $type = '';

    public string $driver = '';

    /** Payment status filter (the filters bar's "status"). */
    public string $status = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Trip::class);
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
    }

    protected function exportTitle(): string
    {
        return __('trips.title');
    }

    protected function authorizeExport(): void
    {
        $this->authorize('viewAny', Trip::class);
    }

    protected function listStateKey(): string
    {
        return 'trips';
    }

    protected function listStateProperties(): array
    {
        return ['warehouse', 'search', 'customer', 'type', 'driver', 'status', 'dateFrom', 'dateTo'];
    }

    protected function restoredListState(): void
    {
        $this->dateFrom = DateRange::day($this->dateFrom);
        $this->dateTo = DateRange::day($this->dateTo);

        if (! array_key_exists($this->type, Trips::typeOptions())) {
            $this->type = '';
        }

        if (! array_key_exists($this->status, Trips::paymentOptions())) {
            $this->status = '';
        }

        if ($this->warehouse !== '' && ! array_key_exists($this->warehouse, $this->warehouseOptions())) {
            $this->warehouse = '';
        }
    }

    public function render(): View
    {
        $warehouses = $this->warehouseOptions();

        return view('livewire.trips.list', [
            'rows' => $rows = $this->rowsOnceLoaded(fn () => $this->trips()),
            'totalCost' => $rows->isEmpty() || $this->dates()->invalid() ? null : Trips::totalCost($this->filters()),
            'warehouses' => count($warehouses) > 1 ? ['' => __('transactions.filters.all_warehouses')] + $warehouses : null,
            'manyWarehouses' => count($warehouses) > 1,
            'customers' => $this->user()->isCustomerUser() ? null : Customer::where('active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'drivers' => Driver::query()->orderBy('name')->orderBy('id')->pluck('name', 'id')->all(),
            // Not paid / Paid: tabs above the table, no Status dropdown.
            'tabs' => StatusTabs::make(
                Trips::paymentOptions(),
                array_map(fn (string $status) => Trips::paymentTone($status), array_combine(array_keys(Trips::paymentOptions()), array_keys(Trips::paymentOptions()))),
                $this->rowsLoaded && ! $this->dates()->invalid() ? Trips::paymentCounts($this->filters()) : null,
                __('lists.tabs.all'),
            ),
            'tripTypes' => Trips::typeOptions(),
            'dateError' => $this->dates()->invalid(),
            'canCreate' => $this->user()->can('create', Trip::class),
        ])->title(__('trips.title'));
    }

    /**
     * @return LengthAwarePaginator<int, TripRow>
     */
    private function trips(): LengthAwarePaginator
    {
        if ($this->dates()->invalid()) {
            return new LengthAwarePaginator([], 0, $this->rowsPerPage(), 1);
        }

        return $this->pageInRange(fn (int $page) => Trips::page($this->filters(), $this->perPage(), $page));
    }

    /**
     * @return array{search: string, customer: string, warehouse: string, type: string, driver: string, status: string, dates: DateRange}
     */
    private function filters(): array
    {
        return [
            'search' => $this->search,
            'customer' => Ids::valid($this->customer) ? $this->customer : '',
            'warehouse' => array_key_exists($this->warehouse, $this->warehouseOptions()) ? $this->warehouse : '',
            'type' => array_key_exists($this->type, Trips::typeOptions()) ? $this->type : '',
            'driver' => Ids::valid($this->driver) ? $this->driver : '',
            'status' => array_key_exists($this->status, Trips::paymentOptions()) ? $this->status : '',
            'dates' => $this->dates(),
        ];
    }

    private function dates(): DateRange
    {
        return new DateRange($this->dateFrom, $this->dateTo);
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
