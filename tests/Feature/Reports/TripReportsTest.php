<?php

use App\Livewire\Reports\ReportPage;
use App\Models\Driver;
use App\Models\StockTransaction;
use App\Models\Trip;
use App\Models\User;
use App\Models\Warehouse;
use App\Reports\Reports;
use App\Services\Stock\PostingService;
use App\Services\Stock\ReceivedLine;
use App\Services\Trips\TripInput;
use App\Services\Trips\TripService;
use App\Support\CompanyTime;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Exports;
use Tests\Support\Stock;

/*
 * The trip reports: Trip cost by driver (what we owe each driver per month)
 * and Delivery notes without a trip (deliveries with no driver or cost yet).
 */

beforeEach(function () {
    $this->stock = Stock::create();
    startIn($this->stock->user, $this->stock->warehouse);
    $this->stock->post('IN', [$this->stock->line('BEANS', 100)]);
    $this->karim = driver(['name' => 'Karim', 'truck_no' => 'TR-1']);
    $this->nour = driver(['name' => 'Nour', 'truck_no' => 'TR-2']);
});

afterEach(function () {
    expect(Stock::ledgerMismatches())->toBe([]);
});

/** A trip written straight to the table: any date, driver, cost and payment. */
function reportTrip(object $test, Driver $driver, string $date, string $cost, string $payment = Trip::NOT_PAID, array $notes = [], ?Warehouse $warehouse = null): string
{
    static $counter = 0;
    $counter++;

    $id = (string) DB::table('trip')->insertGetId([
        'doc_no' => 'TRP-TEST-'.$counter,
        'customer_id' => $test->stock->customer->id,
        'warehouse_id' => ($warehouse ?? $test->stock->warehouse)->id,
        'trip_date' => $date,
        'driver_id' => $driver->id,
        'cost' => $cost,
        'payment_status' => $payment,
        'created_by' => $test->stock->user->id,
    ], 'id');

    foreach ($notes as $note) {
        DB::table('trip_note')->insert(['trip_id' => $id, 'transaction_id' => $note->id]);
    }

    return $id;
}

/** A Delivery note confirmed from an Order and dispatched. */
function reportDispatchedNote(object $test): StockTransaction
{
    $note = $test->stock->confirmOrder([$test->stock->line('BEANS', 1)]);
    app(PostingService::class)->dispatchDelivery($note, $test->stock->user);

    return $note->fresh();
}

/**
 * @return array{rows: list<array<string, mixed>>, footer: list<array<string, mixed>>}
 */
function runReport(string $key, User $user, array $input = []): array
{
    $report = Reports::get($key);
    $filters = $report->normalize($input + ['warehouse' => 'all'], $user);

    return ['rows' => $report->rows($filters, $user)->all(), 'footer' => $report->footer($filters, $user)];
}

it('adds up each driver’s trips per month, paid and not paid', function () {
    $year = CompanyTime::today()->year;
    $notes = [reportDispatchedNote($this), reportDispatchedNote($this), reportDispatchedNote($this)];

    // Karim in March: one trip with 3 notes (its cost counted once), one paid.
    reportTrip($this, $this->karim, "$year-03-02", '300', Trip::NOT_PAID, $notes);
    reportTrip($this, $this->karim, "$year-03-20", '150.50', Trip::PAID);
    // Karim in April, Nour in March.
    reportTrip($this, $this->karim, "$year-04-01", '200', Trip::PAID);
    reportTrip($this, $this->nour, "$year-03-05", '100');

    ['rows' => $rows, 'footer' => $footer] = runReport('trip-cost', $this->stock->user);

    $cells = array_map(fn (array $row) => [
        $row['driver']['text'], $row['trips']['value'], $row['notes']['value'],
        $row['cost']['value'], $row['paid']['value'], $row['not_paid']['value'],
    ], $rows);

    // Newest month first, then by driver.
    expect($cells)->toBe([
        ['Karim', 1.0, 0.0, 200.0, 200.0, 0.0],
        ['Karim', 2.0, 3.0, 450.5, 150.5, 300.0],
        ['Nour', 1.0, 0.0, 100.0, 0.0, 100.0],
    ])
        // No truck column: the driver is enough.
        ->and($rows[1])->not->toHaveKey('truck')
        // The amount owed is plain bold text, no badge.
        ->and($rows[1]['not_paid'])->not->toHaveKey('tone')
        ->and($rows[1]['not_paid']['strong'])->toBeTrue()
        ->and($rows[0]['not_paid'])->not->toHaveKey('strong')
        ->and($footer)->toHaveCount(1)
        ->and($footer[0]['cells']['trips']['value'])->toBe(4.0)
        ->and($footer[0]['cells']['notes']['value'])->toBe(3.0)
        ->and($footer[0]['cells']['cost']['value'])->toBe(750.5)
        ->and($footer[0]['cells']['paid']['value'])->toBe(350.5)
        ->and($footer[0]['cells']['not_paid']['value'])->toBe(400.0);
});

it('filters the trip cost by payment, dates and driver or truck', function () {
    $year = CompanyTime::today()->year;
    reportTrip($this, $this->karim, "$year-03-02", '300');
    reportTrip($this, $this->karim, "$year-03-20", '150', Trip::PAID);
    reportTrip($this, $this->nour, "$year-05-05", '100');

    $notPaid = runReport('trip-cost', $this->stock->user, ['payment' => Trip::NOT_PAID]);
    expect(array_map(fn ($row) => [$row['driver']['text'], $row['cost']['value']], $notPaid['rows']))
        ->toBe([['Nour', 100.0], ['Karim', 300.0]]);

    $march = runReport('trip-cost', $this->stock->user, ['from' => "$year-03-01", 'to' => "$year-03-31"]);
    expect(array_column(array_column($march['rows'], 'driver'), 'text'))->toBe(['Karim']);

    $truck = runReport('trip-cost', $this->stock->user, ['search' => 'tr-2']);
    expect(array_column(array_column($truck['rows'], 'driver'), 'text'))->toBe(['Nour']);
});

it('counts only the notes still on a trip', function () {
    $service = app(TripService::class);
    $kept = reportDispatchedNote($this);
    $dropped = reportDispatchedNote($this);
    $input = fn (array $notes) => new TripInput(
        customerId: $this->stock->customer->id,
        warehouseId: $this->stock->warehouse->id,
        date: CompanyTime::today(),
        noteIds: array_map(fn ($note) => (string) $note->id, $notes),
        driverId: $this->karim->id,
        cost: '300',
        note: null,
        paymentStatus: Trip::NOT_PAID,
    );

    $trip = $service->save($input([$kept, $dropped]), $this->stock->user);
    expect(runReport('trip-cost', $this->stock->user)['rows'][0]['notes']['value'])->toBe(2.0);

    // Unticked on edit: no longer on the trip, and now a note without a trip.
    $service->save($input([$kept]), $this->stock->user, $trip);

    expect(runReport('trip-cost', $this->stock->user)['rows'][0]['notes']['value'])->toBe(1.0)
        ->and(array_column(array_column(runReport('notes-without-trip', $this->stock->user)['rows'], 'reference'), 'text'))
        ->toBe([$dropped->doc_no]);
});

it('lists dispatched and delivered notes that are on no trip', function () {
    $confirmed = $this->stock->confirmOrder([$this->stock->line('BEANS', 1)]);
    $dispatched = reportDispatchedNote($this);
    $delivered = $this->stock->deliver([$this->stock->line('BEANS', 2)]);
    $onTrip = reportDispatchedNote($this);
    reportTrip($this, $this->karim, CompanyTime::today()->toDateString(), '100', notes: [$onTrip]);

    $cancelled = reportDispatchedNote($this);
    app(PostingService::class)->cancel($cancelled, $this->stock->user, 'Customer called');

    $rows = runReport('notes-without-trip', $this->stock->user)['rows'];
    $references = array_column(array_column($rows, 'reference'), 'text');

    expect($references)->toEqualCanonicalizing([$dispatched->doc_no, $delivered->doc_no])
        ->not->toContain($confirmed->doc_no, $onTrip->doc_no, $cancelled->doc_no);

    $byReference = collect($rows)->keyBy(fn ($row) => $row['reference']['text']);
    expect($byReference[$dispatched->doc_no]['status']['text'])->toBe('Dispatched')
        ->and($byReference[$delivered->doc_no]['status']['text'])->toBe('Delivered')
        ->and($byReference[$delivered->doc_no]['delivered'])->not->toBe('')
        ->and($byReference[$dispatched->doc_no]['days']['value'])->toBe(0);

    $onlyDelivered = runReport('notes-without-trip', $this->stock->user, ['status' => 'POSTED'])['rows'];
    expect(array_column(array_column($onlyDelivered, 'reference'), 'text'))->toBe([$delivered->doc_no]);
});

it('shows neither report’s rows from a warehouse the user doesn’t have', function () {
    reportDispatchedNote($this);
    reportTrip($this, $this->karim, CompanyTime::today()->toDateString(), '100');

    $elsewhere = userWithRole('MANAGER', Warehouse::factory()->create());

    expect(runReport('trip-cost', $elsewhere)['rows'])->toBe([])
        ->and(runReport('trip-cost', $elsewhere)['footer'])->toBe([])
        ->and(runReport('notes-without-trip', $elsewhere)['rows'])->toBe([])
        ->and(runReport('notes-without-trip', $this->stock->user)['rows'])->toHaveCount(1);
});

it('gives each trip report its own permission, never to customer users', function () {
    expect(Reports::get('trip-cost')->permission())->toBe('report.trip_cost.view')
        ->and(Reports::get('notes-without-trip')->permission())->toBe('report.notes_without_trip.view')
        ->and(DB::table('permission')->whereIn('code', ['report.trip_cost.view', 'report.notes_without_trip.view'])->pluck('module')->unique()->all())->toBe(['REPORT']);

    $customer = userWithRole('CUSTOMER', $this->stock->warehouse);

    $this->actingAs($customer)->get(route('reports.show', 'trip-cost'))->assertForbidden();
    $this->actingAs($customer)->get(route('reports.show', 'notes-without-trip'))->assertForbidden();
});

it('exports the trip cost with the same rows as the screen', function () {
    $year = CompanyTime::today()->year;
    reportTrip($this, $this->karim, "$year-03-02", '300');
    reportTrip($this, $this->nour, "$year-03-05", '100', Trip::PAID);

    $page = Livewire::actingAs($this->stock->user)->test(ReportPage::class, ['report' => 'trip-cost'])
        ->set('filters.warehouse', 'all')
        ->assertSee('Karim')
        ->assertSee('Nour')
        ->assertSee('400.00');

    $xlsx = Exports::fromDownload($page->call('export', 'xlsx'));
    [, $rows] = Exports::xlsxContent($xlsx['content']);

    // Two drivers, then the Total row.
    expect(collect($rows)->filter(fn ($row) => in_array('Karim', $row, true) || in_array('Nour', $row, true)))->toHaveCount(2);
});

it('names the trip cost dates as delivery dates: a trip has one date', function () {
    $labels = collect(Reports::get('trip-cost')->filters())->mapWithKeys(fn ($filter) => [$filter->name => __($filter->label)]);

    expect($labels['from'])->toBe('Delivery date from')
        ->and($labels['to'])->toBe('Delivery date to')
        ->and(__(Reports::get('trip-cost')->columns()['notes']['label']))->toBe('Delivery notes')
        ->and(__(Reports::get('trip-cost')->columns()['transfers']['label']))->toBe('Transfers');
});

/** A transfer of the fixture customer from the fixture warehouse to Tripoli, in transit. */
function reportTransfer(object $test, float $qty = 1): StockTransaction
{
    $test->tripoli ??= Warehouse::factory()->create(['code' => 'TRP', 'name' => 'Tripoli']);

    return $test->stock->dispatch([$test->stock->line('BEANS', $qty)], $test->tripoli)->fresh();
}

it('counts delivery notes and transfers apart, and filters the trip cost by what trips carry', function () {
    $today = CompanyTime::today()->toDateString();
    reportTrip($this, $this->karim, $today, '300', notes: [reportDispatchedNote($this), reportDispatchedNote($this)]);
    $transferTrip = reportTrip($this, $this->karim, $today, '120', notes: [reportTransfer($this)]);
    DB::table('trip')->where('id', $transferTrip)->update(['trip_type' => Trip::TRANSFER]);

    ['rows' => $rows, 'footer' => $footer] = runReport('trip-cost', $this->stock->user);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['trips']['value'])->toBe(2.0)
        ->and($rows[0]['notes']['value'])->toBe(2.0)
        ->and($rows[0]['transfers']['value'])->toBe(1.0)
        ->and($rows[0]['cost']['value'])->toBe(420.0)
        ->and($footer[0]['cells']['transfers']['value'])->toBe(1.0);

    $transfersOnly = runReport('trip-cost', $this->stock->user, ['type' => Trip::TRANSFER])['rows'];

    expect($transfersOnly[0]['trips']['value'])->toBe(1.0)
        ->and($transfersOnly[0]['notes']['value'])->toBe(0.0)
        ->and($transfersOnly[0]['cost']['value'])->toBe(120.0);
});

it('lists transfers that left with no trip beside the delivery notes', function () {
    $note = reportDispatchedNote($this);
    $inTransit = reportTransfer($this);
    $received = reportTransfer($this, 2);
    $line = (string) DB::table('stock_transaction_line')->where('transaction_id', $received->id)->value('id');
    app(PostingService::class)->receive($received, [$line => new ReceivedLine(2)], userWithRole('MANAGER', $this->tripoli));
    $onTrip = reportTransfer($this);
    $trip = reportTrip($this, $this->karim, CompanyTime::today()->toDateString(), '80', notes: [$onTrip]);
    DB::table('trip')->where('id', $trip)->update(['trip_type' => Trip::TRANSFER]);

    $report = Reports::get('notes-without-trip');
    $rows = collect(runReport('notes-without-trip', $this->stock->user)['rows'])->keyBy(fn ($row) => $row['reference']['text']);

    expect($rows->keys()->all())->toEqualCanonicalizing([$note->doc_no, $inTransit->doc_no, $received->doc_no])
        ->and($rows[$inTransit->doc_no]['type'])->toBe('Transfer')
        ->and($rows[$inTransit->doc_no]['destination'])->toBe('Tripoli')
        ->and($rows[$inTransit->doc_no]['status']['text'])->toBe('In transit')
        ->and($rows[$received->doc_no]['status']['text'])->toBe('Completed')
        ->and($rows[$received->doc_no]['delivered'])->not->toBe('')
        ->and($rows[$note->doc_no]['type'])->toBe('Delivery note')
        ->and($report->title())->toBe('Not on a trip yet');

    // Only transfers; only the ones still on their way (Dispatched = In transit).
    $transfers = runReport('notes-without-trip', $this->stock->user, ['type' => 'TRANSFER'])['rows'];
    $moving = runReport('notes-without-trip', $this->stock->user, ['type' => 'TRANSFER', 'status' => 'DISPATCHED'])['rows'];

    expect(array_column(array_column($transfers, 'reference'), 'text'))->toEqualCanonicalizing([$inTransit->doc_no, $received->doc_no])
        ->and(array_column(array_column($moving, 'reference'), 'text'))->toBe([$inTransit->doc_no])
        // A transfer row opens the transfer.
        ->and($report->link((object) ['transaction_type' => 'TRANSFER', 'doc_no' => $inTransit->doc_no]))->toBe(route('transfer.show', ['reference' => $inTransit->doc_no]));
});
