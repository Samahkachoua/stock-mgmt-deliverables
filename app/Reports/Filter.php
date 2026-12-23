<?php

namespace App\Reports;

use App\Models\Customer;
use App\Models\CustomerBranch;
use App\Models\PalletMovement;
use App\Models\Product;
use App\Models\User;
use App\Support\CompanyTime;
use App\Support\DateRange;
use App\Support\Format;
use App\Support\Ids;
use App\Support\StorageStatuses;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * One filter of a report: how it is shown and how a value from the browser
 * (or remembered in the session) is turned into a safe value for the query
 * (anything unknown falls back to the default). The report page and its
 * export use the same normalized values, so they always show the same rows.
 *
 * Types:
 *   search     free text (item name or code, reference...)
 *   customer   one of the customers the user may see, or '' for all
 *   warehouse  one of the user's warehouses (user_warehouse); default the
 *              user's default warehouse; 'all' = all of them when $allowAll
 *   item       one of the chosen customer's items ('' until chosen)
 *   branch     one of the chosen customer's branches the user may see, or '' for all
 *   date       Y-m-d, or '' for no date (the default): see App\Support\DateRange
 *   number     whole number between $min and $max
 *   select     one of $options (value => label key)
 *   toggle     '1' or ''
 *   storage    an item storage status code, 'none' (not set) or '' for all
 *   month      a month of the daily tracker, Y-m (default this one), or 'all' when $allowAll
 */
final class Filter
{
    /**
     * @param  array<string, string>  $options  select: value => translation key
     */
    private function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $label,
        public readonly string $default = '',
        public readonly array $options = [],
        public readonly bool $allowAll = true,
        public readonly int $min = 0,
        public readonly int $max = 0,
        // date: an empty or invalid value is today (company time zone), so the date is never empty.
        public readonly bool $todayByDefault = false,
    ) {}

    public static function search(string $label = 'reports.filters.search'): self
    {
        return new self('search', 'search', $label);
    }

    public static function customer(): self
    {
        return new self('customer', 'customer', 'reports.filters.customer');
    }

    public static function warehouse(bool $allowAll = true): self
    {
        return new self('warehouse', 'warehouse', 'reports.filters.warehouse', allowAll: $allowAll);
    }

    public static function item(): self
    {
        return new self('item', 'item', 'reports.filters.item');
    }

    /** Comes after Filter::customer(): its branches only. */
    public static function branch(): self
    {
        return new self('branch', 'branch', 'reports.filters.branch');
    }

    /**
     * With $todayByDefault the date is required: empty (or cleared) means today.
     */
    public static function date(string $name, string $label, bool $todayByDefault = false): self
    {
        return new self($name, 'date', $label, todayByDefault: $todayByDefault);
    }

    /**
     * The "Date from" / "Date to" pair every dated report has, empty by default;
     * a report on one kind of date names it (e.g. "Delivery date from").
     *
     * @return array{0: self, 1: self}
     */
    public static function dates(string $fromLabel = 'reports.filters.from', string $toLabel = 'reports.filters.to'): array
    {
        return [self::date('from', $fromLabel), self::date('to', $toLabel)];
    }

    public static function number(string $name, string $label, int $default, int $min, int $max): self
    {
        return new self($name, 'number', $label, (string) $default, min: $min, max: $max);
    }

    /**
     * @param  array<string, string>  $options  value => translation key; the first is the default
     */
    public static function select(string $name, string $label, array $options): self
    {
        return new self($name, 'select', $label, (string) array_key_first($options), $options);
    }

    public static function toggle(string $name, string $label): self
    {
        return new self($name, 'toggle', $label);
    }

    /**
     * The item's storage status (App\Support\StorageStatuses): a code,
     * self::NO_STORAGE for items without one, or '' for all.
     */
    public static function storage(): self
    {
        return new self('storage', 'storage', 'reports.filters.storage_status');
    }

    /**
     * A month of the daily tracker (Y-m): from the first movement the user may
     * see to this month, which is the default.
     */
    public static function month(bool $allowAll = false): self
    {
        return new self('month', 'month', 'reports.columns.month', allowAll: $allowAll);
    }

    /** Storage filter value: items whose storage status is not set. */
    public const NO_STORAGE = 'none';

    /**
     * A safe value for the query. $previous holds the filters normalized so far
     * (the item filter needs the customer).
     *
     * @param  array<string, string>  $previous
     */
    public function normalize(mixed $value, User $user, array $previous): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return match ($this->type) {
            'search' => mb_substr($value, 0, 100),
            'customer' => $value !== '' && Ids::valid($value) && Customer::whereKey($value)->exists() ? $value : '',
            'warehouse' => match (true) {
                $this->allowAll && $value === 'all' => 'all',
                $value !== '' && $user->canAccessWarehouse($value) => $value,
                default => (string) $user->defaultWarehouseId(),
            },
            'item' => $value !== '' && Ids::valid($value) && ($previous['customer'] ?? '') !== ''
                && Product::whereKey($value)->where('customer_id', $previous['customer'])->exists() ? $value : '',
            'branch' => $value !== '' && Ids::valid($value) && self::branches($user, $previous['customer'] ?? '')->whereKey($value)->exists() ? $value : '',
            'date' => DateRange::day($value) !== '' || ! $this->todayByDefault ? DateRange::day($value) : CompanyTime::today()->toDateString(),
            'number' => ctype_digit($value) && (int) $value >= $this->min && (int) $value <= $this->max ? (string) (int) $value : $this->default,
            'select' => array_key_exists($value, $this->options) ? $value : $this->default,
            'toggle' => $value === '1' ? '1' : '',
            'month' => ($this->allowAll && $value === 'all') || array_key_exists($value, self::months()) ? $value : (string) array_key_first(self::months()),
            'storage' => $value === self::NO_STORAGE || isset(StorageStatuses::all()[$value]) ? $value : '',
            default => '',
        };
    }

    /**
     * Options to show for customer / warehouse / item / select filters, value => label.
     *
     * @param  array<string, string>  $filters  normalized
     * @return array<string, string>
     */
    public function choices(User $user, array $filters): array
    {
        return match ($this->type) {
            'customer' => ['' => __('reports.filters.all_customers')] + Customer::orderBy('name')->pluck('name', 'id')->all(),
            'warehouse' => ($this->allowAll ? ['all' => __('reports.filters.all_warehouses')] : [])
                + $user->assignedWarehouses()->pluck('name', 'id')->all(),
            'item' => ['' => __('reports.filters.choose_item')] + (($filters['customer'] ?? '') === '' ? [] : Product::query()
                ->where('customer_id', $filters['customer'])
                ->orderBy('name_en')
                ->get()
                ->mapWithKeys(fn (Product $product) => [$product->id => $product->sku.' · '.$product->name()])
                ->all()),
            'branch' => ['' => __('reports.filters.all_branches')]
                + self::branches($user, $filters['customer'] ?? '')->orderBy('name')->pluck('name', 'id')->all(),
            'select' => array_map(fn (string $key) => __($key), $this->options),
            'month' => ($this->allowAll ? ['all' => __('reports.filters.all_months')] : []) + self::months(),
            'storage' => ['' => __('reports.filters.all_storage')] + StorageStatuses::options()
                + [self::NO_STORAGE => __('items.storage.none')],
            default => [],
        };
    }

    /**
     * @return array<string, string> Y-m => "November 2026", this month first
     */
    private static function months(): array
    {
        $current = CompanyTime::today()->startOfMonth();
        $first = substr((string) (PalletMovement::query()->active()->min('movement_date') ?? ''), 0, 7);
        $months = [];

        for ($month = $current; $month->equalTo($current) || $month->format('Y-m') >= $first && $first !== ''; $month = $month->subMonth()) {
            $months[$month->format('Y-m')] = Format::month($month);
        }

        return $months;
    }

    /**
     * Branches of $customer the user may pick (none until a customer is
     * chosen; a customer user linked to branches: only those).
     *
     * @return EloquentBuilder<CustomerBranch>
     */
    private static function branches(User $user, string $customer): EloquentBuilder
    {
        return CustomerBranch::query()
            ->where('customer_id', Ids::valid($customer) ? $customer : null)
            ->when($user->branchIds() !== [], fn ($query) => $query->whereIn('id', $user->branchIds()));
    }
}
