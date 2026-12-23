<?php

namespace App\Livewire\Transactions;

use App\Livewire\Concerns\DefersRows;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\RemembersListState;
use App\Livewire\Concerns\WithPerPage;
use App\Models\Customer;
use App\Models\CustomerBranch;
use App\Models\User;
use App\Support\DateRange;
use App\Support\Ids;
use App\Support\Lists\StatusTabs;
use App\Support\Notify;
use App\Support\Transactions\Documents;
use App\Support\Transactions\Statuses;
use App\Support\Transactions\TransactionTypes;
use App\Support\Transactions\TypeUi;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * The list page shared by every transaction type (CLAUDE.md "Screen patterns" 1).
 * Lists the documents of the current warehouse (App\Support\Transactions\Documents).
 * Users who may approve the type see documents waiting for approval first,
 * unless they filter on a status. Filters and page are kept in the session,
 * per type (CLAUDE.md "List state"), never in the URL.
 *
 * @phpstan-import-type ListRow from Documents
 */
#[Layout('components.layouts.app')]
class TransactionList extends Component
{
    use DefersRows, ExportsList, RemembersListState, WithoutUrlPagination, WithPagination, WithPerPage;

    public const PER_PAGE = 8;

    /** transaction_type.code, from the route. */
    #[Locked]
    public string $type = '';

    public string $search = '';

    public string $customer = '';

    /** Lists with a Branch column (Delivery notes): the branch of the Order; '' = all. */
    public string $branch = '';

    /** "Date from" / "Date to" on the document's own date; empty = no date filter. */
    public string $dateFrom = '';

    public string $dateTo = '';

    /** Delivery notes: "Delivered from" / "Delivered to" on the day the stock left; empty = no filter. */
    public string $deliveredFrom = '';

    public string $deliveredTo = '';

    public string $status = '';

    /** Transfers: '' (both), incoming or outgoing. */
    public string $direction = '';

    /** One of the user's warehouses, or 'all' of them; starts on validWarehouse(''). */
    public string $warehouse = '';

    /** @var array<string, string>|null per-request cache: the user's warehouses, id => name */
    private ?array $warehouses = null;

    public function mount(string $type): void
    {
        $this->type = TransactionTypes::get($type)->code;
        Gate::authorize($this->typeUi()->viewGate());
        $this->warehouse = $this->validWarehouse($this->warehouse);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'customer', 'branch', 'dateFrom', 'dateTo', 'deliveredFrom', 'deliveredTo', 'status', 'direction', 'warehouse'], true)) {
            $this->resetPage();
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'warehouse') {
            $this->warehouse = $this->validWarehouse($this->warehouse);
        }

        // Branches belong to a customer: another customer, another list of branches.
        if ($property === 'customer') {
            $this->branch = '';
        }

        if (! in_array($property, ['dateFrom', 'dateTo', 'deliveredFrom', 'deliveredTo'], true)) {
            return;
        }

        $this->{$property} = DateRange::day($this->{$property});

        if ($this->datesInvalid()) {
            Notify::error(__('feedback.date_order'), on: $this);
        }
    }

    public function resetFilters(): void
    {
        $this->clearListState();
        // Back to where the list starts: all the user's warehouses, or their default one.
        $this->warehouse = $this->validWarehouse('');
    }

    protected function exportTitle(): string
    {
        return $this->typeUi()->label('title');
    }

    protected function authorizeExport(): void
    {
        Gate::authorize($this->typeUi()->viewGate());
    }

    protected function listStateKey(): string
    {
        return $this->typeUi()->slug();
    }

    protected function listStateProperties(): array
    {
        return ['search', 'customer', 'branch', 'dateFrom', 'dateTo', 'deliveredFrom', 'deliveredTo', 'status', 'direction', 'warehouse'];
    }

    protected function restoredListState(): void
    {
        $this->dateFrom = DateRange::day($this->dateFrom);
        $this->dateTo = DateRange::day($this->dateTo);
        $this->deliveredFrom = DateRange::day($this->deliveredFrom);
        $this->deliveredTo = DateRange::day($this->deliveredTo);
        $this->warehouse = $this->validWarehouse($this->warehouse);

        // A remembered status this type can't have would filter on a choice the list no longer offers.
        if (! array_key_exists($this->status, Statuses::options($this->typeUi()))) {
            $this->status = '';
        }
    }

    public function render(): View
    {
        $type = $this->typeUi();
        $pendingFirst = $type->approvePermission() !== null && Gate::allows($type->approvePermission());
        $statuses = Statuses::options($type);

        return view('livewire.transactions.list', [
            'ui' => $type,
            'rows' => $rows = $this->rowsOnceLoaded(fn () => $this->documents($type, $pendingFirst && $this->status === '')),
            'total' => $rows->isEmpty() ? null : $this->total($type),
            'customers' => Customer::orderBy('name')->pluck('name', 'id')->all(),
            'branches' => $type->hasListColumn('branch') ? $this->branchOptions() : null,
            // Statuses are tabs above the table, not a Status dropdown.
            'tabs' => StatusTabs::wanted($statuses) ? StatusTabs::make(
                $statuses,
                array_map(fn (string $code) => config('transactions.statuses.'.$code.'.token') ?? 'cancelled', array_combine(array_keys($statuses), array_keys($statuses))),
                $this->rowsLoaded && ! $this->datesInvalid() ? Documents::statusCounts($type, $this->warehouseIds(), $this->filters()) : null,
                __('lists.tabs.all'),
            ) : null,
            'dateError' => $this->dates()->invalid(),
            'deliveredDates' => $type->hasListColumn('delivered'),
            'deliveredError' => $this->delivered()->invalid(),
            'directions' => $type->dispatchReceive() ? [
                '' => __('transfers.direction.all'),
                'incoming' => __('transfers.direction.incoming'),
                'outgoing' => __('transfers.direction.outgoing'),
            ] : null,
            // A warehouse filter (and column) only for users who work in more than one.
            'warehouses' => count($this->warehouseOptions()) > 1
                ? ['all' => __('transactions.filters.all_warehouses')] + $this->warehouseOptions()
                : null,
        ])->title($type->label('title'));
    }

    /**
     * Documents of this type in the chosen warehouse, or all the user's.
     *
     * @return LengthAwarePaginator<int, ListRow>
     */
    private function documents(TypeUi $type, bool $pendingFirst): LengthAwarePaginator
    {
        // A "from" after its "to": no query; the page shows the error.
        if ($this->datesInvalid()) {
            return new LengthAwarePaginator([], 0, $this->rowsPerPage(), 1);
        }

        return $this->pageInRange(fn (int $page) => Documents::page($type, $this->warehouseIds(), $this->filters() + [
            'pending_first' => $pendingFirst,
        ], $this->perPage(), $page));
    }

    /**
     * The footer: total quantity of every document the filters match (all pages).
     */
    private function total(TypeUi $type): ?string
    {
        if (! $type->hasListColumn('total') || $this->datesInvalid()) {
            return null;
        }

        return Documents::total($type, $this->warehouseIds(), $this->filters());
    }

    /**
     * @return list<string>
     */
    private function warehouseIds(): array
    {
        return array_map('strval', $this->warehouse === 'all' ? array_keys($this->warehouseOptions()) : [$this->warehouse]);
    }

    /**
     * @return array{search: string, customer: string, branch: string, status: string, dates: DateRange, delivered: DateRange, direction: string}
     */
    private function filters(): array
    {
        return [
            'search' => $this->search,
            'customer' => Ids::valid($this->customer) ? $this->customer : '',
            'branch' => $this->typeUi()->hasListColumn('branch') && Ids::valid($this->branch) ? $this->branch : '',
            'status' => $this->status,
            'dates' => $this->dates(),
            'delivered' => $this->delivered(),
            'direction' => in_array($this->direction, ['incoming', 'outgoing'], true) ? $this->direction : '',
        ];
    }

    /**
     * Branches to filter on: of the chosen customer, or every customer's
     * (CustomerBranch is customer-scoped: a customer user sees only theirs),
     * limited to the user's own branches when they have some.
     *
     * @return array<string, string>
     */
    private function branchOptions(): array
    {
        $user = Auth::user();

        return CustomerBranch::query()
            ->when(Ids::valid($this->customer), fn ($query) => $query->where('customer_id', $this->customer))
            ->when($user instanceof User && $user->branchIds() !== [], fn ($query) => $query->whereIn('id', $user->branchIds()))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private function dates(): DateRange
    {
        return new DateRange($this->dateFrom, $this->dateTo);
    }

    /**
     * Delivery notes: the "Delivered from" / "Delivered to" pair; empty on other types.
     */
    private function delivered(): DateRange
    {
        return $this->typeUi()->hasListColumn('delivered') ? new DateRange($this->deliveredFrom, $this->deliveredTo) : new DateRange;
    }

    private function datesInvalid(): bool
    {
        return $this->dates()->invalid() || $this->delivered()->invalid();
    }

    /**
     * The user's active warehouses, id => name.
     *
     * @return array<string, string>
     */
    private function warehouseOptions(): array
    {
        $user = Auth::user();

        return $this->warehouses ??= $user instanceof User ? $user->assignedWarehouses()->pluck('name', 'id')->all() : [];
    }

    /**
     * 'all', or one of the user's warehouses; anything else (nothing yet, a
     * warehouse taken away) becomes where the type's list starts: all of them
     * (`list_all_warehouses` in config/transactions.php) or their default one.
     */
    private function validWarehouse(string $value): string
    {
        if ($value === 'all' || array_key_exists($value, $this->warehouseOptions())) {
            return $value;
        }

        if ($this->typeUi()->listsAllWarehouses() && count($this->warehouseOptions()) > 1) {
            return 'all';
        }

        $user = Auth::user();

        return $user instanceof User ? (string) $user->defaultWarehouseId() : '';
    }

    private function typeUi(): TypeUi
    {
        return TransactionTypes::get($this->type);
    }
}
