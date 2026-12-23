<?php

use App\Livewire\Reports\ReportPage;
use App\Models\StockTransaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Reports\BackdatedStockReport;
use App\Reports\Reports;
use App\Reports\StockOnHandReport;
use App\Services\Stock\PostingService;
use App\Support\CompanyTime;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Exports;
use Tests\Support\ReportData;
use Tests\Support\Stock;

beforeEach(function () {
    $this->data = ReportData::create();
});

afterEach(function () {
    expect(Stock::ledgerMismatches())->toBe([]);
});

/** A day relative to the company's today, Y-m-d. */
function backdatedDay(int $daysAgo): string
{
    return CompanyTime::today()->subDays($daysAgo)->toDateString();
}

/** Noon of that day in the company time zone, as a UTC timestamp. */
function backdatedNoon(int $daysAgo): string
{
    return CompanyTime::today()->subDays($daysAgo)->setTime(12, 0)->utc()->toDateTimeString();
}

/**
 * Moves every document (and its receipt, delivery and approval) $daysAgo days
 * back, so a test can then date the few it is about. Movements and balances
 * are untouched: only the days they count on change.
 */
function backdateEverything(int $daysAgo): void
{
    DB::table('stock_transaction')->update([
        'document_date' => backdatedDay($daysAgo),
        'received_at' => DB::raw('CASE WHEN received_at IS NULL THEN NULL ELSE '.DB::getPdo()->quote(backdatedNoon($daysAgo)).'::timestamptz END'),
        'delivered_at' => DB::raw('CASE WHEN delivered_at IS NULL THEN NULL ELSE '.DB::getPdo()->quote(backdatedNoon($daysAgo)).'::timestamptz END'),
    ]);
    DB::table('approval')->whereNotNull('decided_at')->update(['decided_at' => backdatedNoon($daysAgo)]);
}

/**
 * The report's raw rows (ids, expiry date, quantity) with these filters.
 *
 * @param  array<string, string>  $filters
 * @return list<object>
 */
function backdatedRaw(User $user, array $filters = []): array
{
    // As the user: the scoped models (warehouses, customer) follow who is signed in.
    Auth::setUser($user);
    $report = new BackdatedStockReport;
    $normalized = $report->normalize(['warehouse' => 'all'] + $filters, $user);

    return (fn () => $this->query($normalized, $user))->call($report)->get()->all();
}

/**
 * Base quantity per "warehouse|customer|product|expiry" of the report.
 *
 * @param  array<string, string>  $filters
 * @return array<string, float>
 */
function backdatedQuantities(User $user, array $filters = []): array
{
    return collect(backdatedRaw($user, $filters))
        ->mapWithKeys(fn (object $row) => ["$row->warehouse_id|$row->customer_id|$row->product_id|".($row->expiry_date ?? '') => (float) $row->qty])
        ->sortKeys()
        ->all();
}

/** The report's quantity of one item in one warehouse (all its expiry dates), or null without a row. */
function backdatedQty(User $user, string $productId, Warehouse $warehouse, string $to, string $from = ''): ?float
{
    $rows = collect(backdatedRaw($user, ['to' => $to, 'from' => $from]))
        ->where('product_id', $productId)
        ->where('warehouse_id', $warehouse->id);

    return $rows->isEmpty() ? null : (float) $rows->sum('qty');
}

/**
 * The report page with these filters, rows loaded.
 *
 * @param  array<string, string>  $filters
 */
function backdatedPage(User $user, Warehouse $current, array $filters = []): Testable
{
    startIn($user, $current);
    session()->forget('list_state');

    $component = Livewire::actingAs($user)->test(ReportPage::class, ['report' => 'backdated-stock']);

    return ($filters === [] ? $component : $component->set('filters', $filters))->call('loadRows');
}

it('equals the stock on hand exactly when the date is today', function () {
    $d = $this->data;
    // A cancelled receipt adds up to nothing.
    $receipt = $d->stock->post('IN', [$d->stock->line('YOGURT', 5, expiry: CompanyTime::today()->addDays(200)->toDateString())]);
    app(PostingService::class)->cancel($receipt, $d->admin, 'Entered twice');

    $balances = DB::table('stock_balance')
        ->whereIn('warehouse_id', [$d->beirut->id, $d->tripoli->id])
        ->groupBy('warehouse_id', 'customer_id', 'product_id', 'expiry_date')
        ->havingRaw('sum(qty_base) <> 0')
        ->selectRaw('warehouse_id, customer_id, product_id, expiry_date, sum(qty_base) as qty')
        ->get()
        ->mapWithKeys(fn (object $row) => ["$row->warehouse_id|$row->customer_id|$row->product_id|".($row->expiry_date ?? '') => (float) $row->qty])
        ->sortKeys()
        ->all();

    expect(backdatedQuantities($d->admin))->toBe($balances)
        ->and(backdatedQuantities($d->admin, ['to' => backdatedDay(0)]))->toBe($balances);

    // Per item, the same as the Stock page (leaving out its rows of stock only on its way in).
    $stockPage = new StockOnHandReport;
    $filters = $stockPage->normalize(['warehouse' => 'all'], $d->admin);
    $onHand = collect((fn () => $this->query($filters, $d->admin))->call($stockPage)->get())
        ->filter(fn (object $row) => (float) $row->qty > 0)
        ->mapWithKeys(fn (object $row) => ["$row->warehouse_id|$row->customer_id|$row->product_id" => (float) $row->qty])->sortKeys()->all();
    $perItem = collect(backdatedRaw($d->admin))
        ->groupBy(fn (object $row) => "$row->warehouse_id|$row->customer_id|$row->product_id")
        ->map(fn ($rows) => (float) $rows->sum('qty'))->sortKeys()->all();

    expect($perItem)->toBe($onHand);
});

it('counts a movement on the To date and not one dated the day after', function () {
    $d = $this->data;
    backdateEverything(30);
    $receipt = $d->stock->post('IN', [$d->stock->line('BEANS', 10)]);
    DB::table('stock_transaction')->where('id', $receipt->id)->update(['document_date' => backdatedDay(5)]);

    $beans = $d->stock->id('BEANS');
    expect(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(6)))->toBe(28.0)
        ->and(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(5)))->toBe(38.0)
        ->and(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(0)))->toBe(38.0)
        // Before anything: no rows at all.
        ->and(backdatedRaw($d->admin, ['to' => backdatedDay(31)]))->toBe([]);
});

it('takes a transfer out of the source on its date and into the destination on the day it was received', function () {
    $d = $this->data;
    backdateEverything(30);
    // Rice: 3 sent from Beirut five days ago, 2 received in Tripoli two days ago (1 missing).
    DB::table('stock_transaction')->where('id', $d->shortTransfer->id)->update(['document_date' => backdatedDay(5), 'received_at' => backdatedNoon(2)]);
    $rice = $d->rice->id;

    expect(backdatedQty($d->admin, $rice, $d->beirut, backdatedDay(6)))->toBe(12.0)
        ->and(backdatedQty($d->admin, $rice, $d->beirut, backdatedDay(5)))->toBe(9.0)
        // On the way (days 5 to 3): in neither warehouse.
        ->and(backdatedQty($d->admin, $rice, $d->tripoli, backdatedDay(3)))->toBe(6.0)
        ->and(backdatedQty($d->admin, $rice, $d->tripoli, backdatedDay(2)))->toBe(8.0);

    // The Beans transfer still in transit: out of Beirut, nothing in Tripoli.
    expect(backdatedQty($d->admin, $d->stock->id('BEANS'), $d->tripoli, backdatedDay(0)))->toBeNull();
});

it('leaves out an adjustment dated after the To date', function () {
    $d = $this->data;
    backdateEverything(30);
    $count = $d->stock->post('ADJUSTMENT', [$d->stock->line('BEANS', '30')], by: $d->admin, reason: 'STOCK_COUNT_VARIANCE');
    expect($count->fresh()->status)->toBe('POSTED');

    $beans = $d->stock->id('BEANS');
    expect(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(1)))->toBe(28.0)
        ->and(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(0)))->toBe(30.0);
});

it('counts a damage waiting for approval only from the day it is approved', function () {
    $d = $this->data;
    backdateEverything(30);
    DB::table('approval_threshold')->insert(['scope' => 'GLOBAL', 'transaction_type' => 'DAMAGE', 'qty_base' => 1]);
    $damage = $d->stock->post('DAMAGE', [$d->stock->line('BEANS', 5)], reason: 'HANDLING');
    expect($damage->fresh()->status)->toBe('PENDING_APPROVAL');

    DB::table('stock_transaction')->where('id', $damage->id)->update(['document_date' => backdatedDay(10)]);
    $beans = $d->stock->id('BEANS');

    // Waiting: not counted on any day.
    expect(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(0)))->toBe(28.0);

    app(PostingService::class)->approve(StockTransaction::findOrFail($damage->id), $d->admin);
    DB::table('approval')->where('transaction_id', $damage->id)->update(['decided_at' => backdatedNoon(4)]);

    // Dated ten days ago, approved four days ago: counted from the approval.
    expect(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(5)))->toBe(28.0)
        ->and(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(4)))->toBe(23.0)
        ->and(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(0)))->toBe(23.0);
});

it('takes a delivery note out on the day it was delivered', function () {
    $d = $this->data;
    backdateEverything(30);
    $note = DB::table('stock_transaction')->where('transaction_type', 'OUT')->value('id');
    DB::table('stock_transaction')->where('id', $note)->update(['document_date' => backdatedDay(10), 'delivered_at' => backdatedNoon(3)]);
    $beans = $d->stock->id('BEANS');

    expect(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(4)))->toBe(40.0)
        ->and(backdatedQty($d->admin, $beans, $d->beirut, backdatedDay(3)))->toBe(28.0);
});

it('flags expired lots and negative balances and hides zero ones', function () {
    $d = $this->data;
    $page = backdatedPage($d->admin, $d->beirut, ['customer' => $d->acme->id]);
    $rows = collect($page->viewData('rows')->items())->pluck('cells');
    $yogurt = $rows->where('code.text', 'YOGURT')->values();

    // Expired against the As of day: the lot that expired two days ago.
    expect($yogurt)->toHaveCount(3)
        ->and($yogurt[0]['expiry']['tone'])->toBe('rejected')
        ->and($yogurt[0]['expiry']['text'])->toBe(Format::date(CompanyTime::today()->subDays(2)).' · Expired')
        ->and($yogurt[1]['expiry'])->not->toHaveKey('tone')
        ->and($rows->firstWhere('code.text', 'BEANS')['expiry'])->toBe('');

    // As of three days ago it was not expired yet.
    backdateEverything(30);
    $earlier = collect(backdatedPage($d->admin, $d->beirut, ['customer' => $d->acme->id, 'to' => backdatedDay(3)])->viewData('rows')->items())->pluck('cells');
    expect($earlier->where('code.text', 'YOGURT')->first()['expiry'])->not->toHaveKey('tone');

    // A receipt dated after what took the stock out: below zero before it, shown and flagged.
    $receipt = DB::table('stock_transaction')->where('transaction_type', 'IN')->where('customer_id', $d->acme->id)->value('id');
    DB::table('stock_transaction')->where('id', $receipt)->update(['document_date' => backdatedDay(5)]);
    $beans = collect(backdatedPage($d->admin, $d->beirut, ['customer' => $d->acme->id, 'to' => backdatedDay(10)])->viewData('rows')->items())
        ->pluck('cells')->firstWhere('code.text', 'BEANS');
    expect($beans['qty']['value'])->toBe(-32.0)
        ->and($beans['qty']['tone'])->toBe('rejected')
        ->and($beans['qty']['text'])->toContain('Check');

    // Phones all gone: no row (zero is left out).
    DB::table('stock_transaction')->where('id', $receipt)->update(['document_date' => backdatedDay(30)]);
    expect(backdatedQty($d->admin, $d->stock->id('PHONE'), $d->beirut, backdatedDay(0)))->toBe(2.0);
    $d->stock->post('OUT', [$d->stock->line('PHONE', 2, serials: ['SN-1', 'SN-2'])]);
    expect(backdatedQty($d->admin, $d->stock->id('PHONE'), $d->beirut, backdatedDay(0)))->toBeNull();
});

it('with a Date from keeps only lines that moved in the period, with their whole balance', function () {
    $d = $this->data;
    backdateEverything(30);
    $d->stock->post('IN', [$d->stock->line('BEANS', 3)]);

    $rows = backdatedRaw($d->admin, ['from' => backdatedDay(1), 'to' => backdatedDay(0)]);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->product_id)->toBe($d->stock->id('BEANS'))
        ->and((float) $rows[0]->qty)->toBe(31.0)
        // Without a Date from: every line with a balance.
        ->and(count(backdatedRaw($d->admin, ['to' => backdatedDay(0)])))->toBeGreaterThan(1);
});

it('shows only the warehouses and the customer the user may see', function () {
    $d = $this->data;

    // An operator has no permission for it.
    startIn($d->tripoliOperator, $d->tripoli);
    Livewire::actingAs($d->tripoliOperator)->test(ReportPage::class, ['report' => 'backdated-stock'])->assertForbidden();

    // Tripoli only, even when asking for Beirut.
    $tripoli = backdatedRaw($d->auditorTripoli, ['warehouse' => $d->beirut->id]);
    expect($tripoli)->not->toBe([])
        ->and(collect($tripoli)->pluck('warehouse_id')->unique()->values()->all())->toBe([$d->tripoli->id]);

    // A customer's own login: only that customer's stock, even when asking for another.
    $portal = backdatedRaw($d->acmePortal, ['customer' => $d->cedar->id]);
    expect($portal)->not->toBe([])
        ->and(collect($portal)->pluck('customer_id')->unique()->values()->all())->toBe([$d->acme->id]);
});

it('starts on today, adds Customer and Warehouse columns only when needed, and totals per unit', function () {
    $d = $this->data;
    $page = backdatedPage($d->admin, $d->beirut);

    expect($page->get('filters')['to'])->toBe(backdatedDay(0))
        ->and($page->get('filters')['warehouse'])->toBe($d->beirut->id)
        // No cards above the table: the filters already say it.
        ->and($page->viewData('summary'))->toBe([]);

    $report = Reports::get('backdated-stock');
    expect(array_keys($report->columnsFor($page->get('filters'))))->toBe(['code', 'item', 'customer', 'storage', 'expiry', 'unit', 'qty'])
        ->and(array_keys($report->columnsFor(['warehouse' => 'all', 'customer' => $d->acme->id])))->toBe(['code', 'item', 'warehouse', 'storage', 'expiry', 'unit', 'qty']);

    // Clearing the date goes back to today.
    $page->set('filters.to', '');
    expect($page->get('filters')['to'])->toBe(backdatedDay(0));

    // Every item here is counted in Piece: one total row, the sum of the rows.
    $rows = collect($page->viewData('rows')->items())->pluck('cells');
    $footer = $page->viewData('footer');
    expect($footer)->toHaveCount(1)
        ->and($footer[0]['cells']['unit'])->toBe(Format::unit('PC'))
        ->and($footer[0]['cells']['qty']['value'])->toBe((float) $rows->sum('qty.value'));
});

it('exports Excel laid out like Stock by expiry, and a PDF printout with the filters and a signature', function () {
    $d = $this->data;
    $page = backdatedPage($d->admin, $d->beirut, ['customer' => $d->acme->id]);
    $onScreen = collect($page->viewData('rows')->items())->pluck('cells');

    // Excel: the headings on the first row, one group per item with its expiry dates, then its Total row.
    $xlsx = Exports::fromDownload($page->call('export', 'xlsx'));
    [$header, $rows] = Exports::xlsxContent($xlsx['content']);
    $yogurt = array_values(array_filter($rows, fn (array $row) => str_starts_with((string) $row[0], 'YOGURT')));
    $yogurtTotal = $yogurt[array_key_last($yogurt)];

    expect($header)->toBe(['SKU', 'Item', 'Storage status', 'Expiry date', 'Unit', 'Quantity'])
        // The item on its first row only (its other expiry dates leave it empty), then "YOGURT Total".
        ->and($yogurt)->toHaveCount(2)
        ->and($yogurt[0][1])->toBe('Yogurt')
        ->and($yogurtTotal[0])->toBe('YOGURT Total')
        ->and((float) $yogurtTotal[5])->toBe((float) $onScreen->where('code.text', 'YOGURT')->sum('qty.value'))
        ->and(end($rows)[0])->toBe('Grand total')
        ->and((float) end($rows)[5])->toBe((float) $onScreen->sum('qty.value'));

    $pdf = Exports::pdfText(Exports::fromDownload($page->call('export', 'pdf'))['content']);
    expect($pdf)->toContain('Backdated stock expiry')
        ->and($pdf)->toContain('As of: '.Format::date(CompanyTime::today()))
        ->and($pdf)->toContain('Beirut Main')
        ->and($pdf)->toContain('Signature')
        ->and($pdf)->toContain(__('print.letterhead.location'));
});

it('reads the ledger in the database, with one query per figure', function () {
    $d = $this->data;
    $report = new BackdatedStockReport;
    $filters = $report->normalize(['warehouse' => 'all'], $d->admin);

    DB::enableQueryLog();
    $report->paginate($filters, $d->admin, 1);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // Grouped in SQL: the movements are never loaded one by one.
    expect($queries->filter(fn (string $sql) => str_contains($sql, 'stock_movement'))->every(fn (string $sql) => str_contains($sql, 'group by')))->toBeTrue();
});

it('is a read-only report with its own permission', function () {
    expect(Reports::get('backdated-stock')->permission())->toBe('report.backdated_stock.view')
        ->and(DB::table('permission')->where('code', 'report.backdated_stock.view')->value('module'))->toBe('REPORT')
        ->and(CarbonImmutable::parse(backdatedDay(0))->isSameDay(CompanyTime::today()))->toBeTrue();
});
