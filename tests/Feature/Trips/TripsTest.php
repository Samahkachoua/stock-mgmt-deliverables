<?php

use App\Livewire\Settings\Drivers;
use App\Livewire\Trips\TripForm;
use App\Livewire\Trips\TripList;
use App\Livewire\Trips\TripPage;
use App\Models\Product;
use App\Models\StockTransaction;
use App\Models\Trip;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Stock\PostingService;
use App\Services\Stock\ReceivedLine;
use App\Services\Trips\Exceptions\NoteNotAvailable;
use App\Services\Trips\Exceptions\NoteOnOtherTrip;
use App\Services\Trips\Exceptions\TripInvalid;
use App\Services\Trips\TripInput;
use App\Services\Trips\TripService;
use App\Support\CompanyTime;
use App\Support\Trips\TripNotes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Tests\Support\Exports;
use Tests\Support\Stock;

/*
 * Trips (Outbound › Trips): one truck run for a customer, warehouse and
 * delivery date, carrying that day's Dispatched / Delivered Delivery notes,
 * with a driver, a cost, a note and Paid / Not paid. Nothing on the notes changes.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    startIn($this->stock->user, $this->stock->warehouse);

    // A frozen item beside the beans (ambient), and a service.
    $pc = Unit::where('code', 'PC')->firstOrFail();
    $ice = Product::create([
        'customer_id' => $this->stock->customer->id, 'sku' => 'ICE', 'name_en' => 'Ice cream',
        'base_unit_id' => $pc->id, 'storage_status' => 'FROZEN',
    ]);
    $ice->units()->create(['unit_id' => $pc->id, 'factor_to_base' => 1, 'is_default' => true]);
    $this->stock->items['ICE'] = $ice;
    $this->stock->items['BEANS']->update(['storage_status' => 'AMBIENT']);

    $this->stock->post('IN', [$this->stock->line('BEANS', 100), $this->stock->line('ICE', 100)]);
    $this->driver = driver(['name' => 'Semah']);
});

function tripInput(object $test, array $notes, array $overrides = []): TripInput
{
    return new TripInput(...$overrides + [
        'customerId' => $test->stock->customer->id,
        'warehouseId' => $test->stock->warehouse->id,
        'date' => CompanyTime::today(),
        'noteIds' => array_map(fn (StockTransaction $note) => (string) $note->id, $notes),
        'driverId' => $test->driver->id,
        'cost' => '300',
        'note' => null,
        'paymentStatus' => Trip::NOT_PAID,
    ]);
}

/** A Delivery note confirmed from an Order and dispatched: what a trip carries. */
function dispatchedNote(object $test, array $lines): StockTransaction
{
    $note = $test->stock->confirmOrder($lines);
    app(PostingService::class)->dispatchDelivery($note, $test->stock->user);

    return $note->fresh();
}

it('lists the day’s dispatched and delivered notes with their items per storage status', function () {
    $confirmed = $this->stock->confirmOrder([$this->stock->line('BEANS', 1)]);
    $dispatched = dispatchedNote($this, [$this->stock->line('BEANS', 2), $this->stock->line('ICE', 1)]);
    $delivered = $this->stock->deliver([$this->stock->line('ICE', 3)]);

    $rows = TripNotes::candidates($this->stock->customer->id, $this->stock->warehouse->id, CompanyTime::today()->toDateString());

    expect(array_column($rows, 'id'))->toEqualCanonicalizing([(string) $dispatched->id, (string) $delivered->id])
        ->not->toContain((string) $confirmed->id)
        ->and(collect($rows)->firstWhere('id', (string) $dispatched->id)['storage'])->toBe(['AMBIENT' => 1, 'FROZEN' => 1])
        ->and(TripNotes::label(TripNotes::storage([(string) $dispatched->id, (string) $delivered->id])))->toBe('Ambient: 1 item · Frozen: 1 item');

    // Another day lists nothing.
    expect(TripNotes::candidates($this->stock->customer->id, $this->stock->warehouse->id, CompanyTime::today()->addDay()->toDateString()))->toBe([]);
});

it('saves a trip from the form without touching its notes', function () {
    $first = dispatchedNote($this, [$this->stock->line('BEANS', 2), $this->stock->line('ICE', 1)]);
    $second = dispatchedNote($this, [$this->stock->line('ICE', 1)]);

    Livewire::actingAs($this->stock->user)->test(TripForm::class)
        ->call('chooseCustomer', $this->stock->customer->id)
        ->assertSee($first->doc_no)
        ->assertSee($second->doc_no)
        ->assertSee('Frozen: 1 item')
        ->set('noteIds', [(string) $first->id, (string) $second->id])
        ->assertSee('2 delivery notes · Ambient: 1 item · Frozen: 1 item')
        ->set('driverId', $this->driver->id)
        ->set('cost', '400')
        ->set('note', 'Two malls')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('trips.show', ['reference' => 'TRP-ACME-'.CompanyTime::now()->year.'-000001']));

    $trip = Trip::where('doc_no', 'TRP-ACME-'.CompanyTime::now()->year.'-000001')->firstOrFail();

    expect($trip->cost)->toBe('400.00')
        ->and($trip->payment_status)->toBe(Trip::NOT_PAID)
        ->and($trip->note)->toBe('Two malls')
        ->and(array_column(TripNotes::onTrip($trip->id), 'id'))->toEqualCanonicalizing([(string) $first->id, (string) $second->id])
        ->and($first->fresh()->status)->toBe('DISPATCHED')
        ->and(DB::table('audit_log')->where('entity', 'trip')->where('entity_id', $trip->id)->value('action'))->toBe('CREATE');
});

it('needs a note, a driver and a cost before saving', function () {
    dispatchedNote($this, [$this->stock->line('BEANS', 2)]);

    Livewire::actingAs($this->stock->user)->test(TripForm::class)
        ->call('chooseCustomer', $this->stock->customer->id)
        ->set('cost', '-5')
        ->call('save')
        ->assertHasErrors(['notes', 'driver', 'cost']);

    expect(Trip::count())->toBe(0);
});

it('asks before a new date clears the ticked notes', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $tomorrow = CompanyTime::today()->addDay()->toDateString();

    Livewire::actingAs($this->stock->user)->test(TripForm::class)
        ->call('chooseCustomer', $this->stock->customer->id)
        ->set('noteIds', [(string) $note->id])
        ->call('chooseDate', $tomorrow)
        ->assertSet('pending', ['date', $tomorrow])
        ->assertSet('noteIds', [(string) $note->id])
        ->call('confirmHeaderChange')
        ->assertSet('date', $tomorrow)
        ->assertSet('noteIds', []);
});

it('refuses a note that is not dispatched yet or already on another trip', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $service = app(TripService::class);
    $trip = $service->save(tripInput($this, [$note]), $this->stock->user);

    expect(fn () => $service->save(tripInput($this, [$note]), $this->stock->user))
        ->toThrow(NoteOnOtherTrip::class, $note->doc_no.' is already on trip '.$trip->doc_no.'.');

    $confirmed = $this->stock->confirmOrder([$this->stock->line('BEANS', 1)]);

    expect(fn () => $service->save(tripInput($this, [$confirmed]), $this->stock->user))
        ->toThrow(NoteNotAvailable::class, $confirmed->doc_no.' isn’t dispatched or delivered');

    // A delivered note may go on a trip.
    $delivered = $this->stock->deliver([$this->stock->line('ICE', 1)]);

    expect($service->save(tripInput($this, [$delivered]), $this->stock->user)->doc_no)->toStartWith('TRP-ACME-');
});

it('keeps a note delivered since on its trip, and frees a note unticked on edit', function () {
    $kept = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $dropped = dispatchedNote($this, [$this->stock->line('ICE', 2)]);
    $service = app(TripService::class);
    $trip = $service->save(tripInput($this, [$kept, $dropped]), $this->stock->user);

    // Delivered after the trip was made: still on it when the trip is edited.
    app(PostingService::class)->deliver($kept, Stock::deliveredInFull($kept), $this->stock->user);

    $service->save(tripInput($this, [$kept->fresh()], ['cost' => '250.5']), $this->stock->user, $trip);

    expect(array_column(TripNotes::onTrip($trip->id), 'id'))->toBe([(string) $kept->id])
        ->and($trip->fresh()->cost)->toBe('250.50')
        ->and(TripNotes::tripOf((string) $dropped->id))->toBeNull();

    // The unticked note can go on another trip now.
    $other = $service->save(tripInput($this, [$dropped]), $this->stock->user);

    expect(TripNotes::tripOf((string) $dropped->id))->toBe(['id' => (string) $other->id, 'reference' => $other->doc_no]);
});

it('saves the same form once when it is submitted twice', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $input = tripInput($this, [$note], ['requestId' => '6f1c2a8e-1b2c-4d5e-8f90-123456789abc']);

    $first = app(TripService::class)->save($input, $this->stock->user);
    $again = app(TripService::class)->save($input, $this->stock->user);

    expect($again->id)->toBe($first->id)
        ->and(Trip::count())->toBe(1);
});

it('marks a trip paid and not paid from its details page', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$note]), $this->stock->user);

    Livewire::actingAs($this->stock->user)->test(TripPage::class, ['reference' => $trip->doc_no])
        ->assertSee($note->doc_no)
        ->assertSee('Semah')
        ->assertSee('Not paid')
        ->call('markPaid')
        ->assertSee('Mark as not paid');

    expect($trip->fresh()->payment_status)->toBe(Trip::PAID)
        ->and($trip->fresh()->getAttribute('paid_by'))->toBe($this->stock->user->id)
        ->and(DB::table('audit_log')->where('entity', 'trip')->where('entity_id', $trip->id)->orderByDesc('id')->value('action'))->toBe('PAID');

    Livewire::actingAs($this->stock->user)->test(TripPage::class, ['reference' => $trip->doc_no])->call('markNotPaid');

    expect($trip->fresh()->payment_status)->toBe(Trip::NOT_PAID)
        ->and($trip->fresh()->getAttribute('paid_at'))->toBeNull();
});

it('lists trips, filtered by payment status, and finds one by a delivery note number', function () {
    $paidNote = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $openNote = dispatchedNote($this, [$this->stock->line('ICE', 2)]);
    $service = app(TripService::class);
    $paid = $service->save(tripInput($this, [$paidNote], ['paymentStatus' => Trip::PAID]), $this->stock->user);
    $open = $service->save(tripInput($this, [$openNote]), $this->stock->user);

    Livewire::actingAs($this->stock->user)->test(TripList::class)
        ->call('loadRows')
        ->assertSee($paid->doc_no)
        ->assertSee($open->doc_no)
        ->set('status', Trip::PAID)
        ->assertSee($paid->doc_no)
        ->assertDontSee($open->doc_no)
        ->set('status', '')
        ->set('search', $openNote->doc_no)
        ->assertSee($open->doc_no)
        ->assertDontSee($paid->doc_no);
});

it('lists a trip like the trip sheet: one line per delivery note, the trip’s cells spanning them', function () {
    $first = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $second = dispatchedNote($this, [$this->stock->line('ICE', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$first, $second], ['cost' => '400', 'note' => 'Two malls']), $this->stock->user);
    $order = DB::table('stock_draft')->where('id', $first->draft_id)->value('doc_no');

    $html = Livewire::actingAs($this->stock->user)->test(TripList::class)->call('loadRows')->html();

    // One date only, the delivery date: no Order number, no order date.
    // Merged: trip, trip for, delivery date, driver, cost, status, note.
    expect($html)->toContain($first->doc_no)
        ->toContain($second->doc_no)
        ->not->toContain($order)
        ->not->toContain('data-col="order_date"')
        ->toContain('Delivery date from')
        ->toContain('Delivery date to')
        ->toContain('400.00')
        ->toContain('Two malls')
        ->and(substr_count($html, 'data-card-row="continued"'))->toBe(1)
        ->and(substr_count($html, 'rowspan="2"'))->toBe(7)
        ->and(substr_count($html, '>'.$trip->doc_no.'<'))->toBe(1);

    // A trip with one note is one plain line: nothing merged, nothing continued.
    $single = dispatchedNote($this, [$this->stock->line('BEANS', 1)]);
    $alone = app(TripService::class)->save(tripInput($this, [$single]), $this->stock->user);
    $html = Livewire::actingAs($this->stock->user)->test(TripList::class)->call('loadRows')->html();

    expect(substr_count($html, '>'.$alone->doc_no.'<'))->toBe(1)
        ->and(substr_count($html, 'data-card-row="continued"'))->toBe(1)
        ->and(substr_count($html, 'rowspan="2"'))->toBe(7)
        ->and($html)->not->toContain('rowspan="1"');
});

it('exports trips to Excel as boxed blocks, the trip’s cells merged, every other trip shaded', function () {
    $two = app(TripService::class)->save(tripInput($this, [
        dispatchedNote($this, [$this->stock->line('BEANS', 2)]),
        dispatchedNote($this, [$this->stock->line('ICE', 2)]),
    ]), $this->stock->user);
    $one = app(TripService::class)->save(tripInput($this, [dispatchedNote($this, [$this->stock->line('BEANS', 1)])]), $this->stock->user);

    $page = Livewire::actingAs($this->stock->user)->test(TripList::class)->call('loadRows');
    $sheet = Exports::xlsxSheet(Exports::fromDownload($page->call('export', 'xlsx'))['content']);

    // Newest first: the one-note trip on row 2, the two-note trip on rows 3-4.
    // Columns: Trip, Trip for, Location, Delivery date, Driver, Cost, DN / Transfer #, Status, Note.
    expect($sheet->getCell('A2')->getValue())->toBe($one->doc_no)
        ->and($sheet->getCell('A3')->getValue())->toBe($two->doc_no)
        ->and(array_keys($sheet->getMergeCells()))->toEqualCanonicalizing(['A3:A4', 'B3:B4', 'D3:D4', 'E3:E4', 'F3:F4', 'H3:H4', 'I3:I4'])
        ->and($sheet->getStyle('A2')->getFill()->getFillType())->toBe(Fill::FILL_NONE)
        ->and($sheet->getStyle('G4')->getFill()->getStartColor()->getRGB())->toBe('F1F3F5')
        ->and($sheet->getStyle('A3')->getBorders()->getTop()->getBorderStyle())->toBe(Border::BORDER_MEDIUM)
        ->and($sheet->getStyle('G4')->getBorders()->getBottom()->getBorderStyle())->toBe(Border::BORDER_MEDIUM);
});

it('shows the trip on its delivery notes and prints it', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$note]), $this->stock->user);

    $this->actingAs($this->stock->user)
        ->get(route('delivery-note.show', ['reference' => $note->doc_no]))
        ->assertOk()
        ->assertSee($trip->doc_no)
        ->assertSee(route('trips.show', ['reference' => $trip->doc_no]));

    $this->actingAs($this->stock->user)
        ->get(route('trips.print', ['reference' => $trip->doc_no]))
        ->assertOk()
        ->assertSee($note->doc_no)
        ->assertSee('Ambient: 1 item');
});

it('opens trips only with the trip permissions and in the user’s warehouses', function () {
    $operator = userWithRole('OPERATOR', $this->stock->warehouse);
    $clerk = userWithRole('DATA_ENTRY', $this->stock->warehouse);
    $elsewhere = userWithRole('DATA_ENTRY');

    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$note]), $this->stock->user);

    $this->actingAs($operator)->get(route('trips'))->assertForbidden();
    $this->actingAs($clerk)->get(route('trips'))->assertOk();
    $this->actingAs($clerk)->get(route('trips.create'))->assertOk();
    $this->actingAs($clerk)->get(route('trips.show', ['reference' => $trip->doc_no]))->assertOk();
    $this->actingAs($elsewhere)->get(route('trips.show', ['reference' => $trip->doc_no]))->assertNotFound();
});

it('keeps a driver who is on a trip', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    app(TripService::class)->save(tripInput($this, [$note]), $this->stock->user);

    Livewire::actingAs(userWithRole('DATA_ENTRY'))
        ->test(Drivers::class)
        ->call('askDelete', $this->driver->id)
        ->assertHasErrors('delete.'.$this->driver->id);

    expect($this->driver->fresh())->not->toBeNull();
});

it('takes the date for the number from the company calendar', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$note]), $this->stock->user);

    expect($trip->doc_no)->toStartWith('TRP-ACME-'.CompanyTime::now()->year.'-')
        ->and(CarbonImmutable::parse($trip->trip_date)->toDateString())->toBe(CompanyTime::today()->toDateString());
});

it('renders the trip pages in Arabic, right to left, with numbers kept left to right', function () {
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$note]), $this->stock->user);
    $this->stock->user->update(['preferred_lang' => 'ar']);

    foreach ([route('trips'), route('trips.create'), route('trips.show', ['reference' => $trip->doc_no]), route('trips.edit', ['reference' => $trip->doc_no])] as $url) {
        $this->actingAs($this->stock->user)->get($url)
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee(__('trips.title', [], 'ar'));
    }

    $this->actingAs($this->stock->user)->get(route('trips.show', ['reference' => $trip->doc_no]))
        ->assertSee('<span dir="ltr" class="tabular">'.$note->doc_no.'</span>', false)
        ->assertSee(__('trips.payment.not_paid', [], 'ar'));
});

/*
 * Transfer trips: "Trip for: Transfers" carries the customer's transfers
 * leaving the trip's warehouse on its date, In transit or Received; a trip
 * never mixes them with Delivery notes.
 */

/** A transfer of the fixture customer from the fixture warehouse to Tripoli, in transit. */
function tripTransfer(object $test, array $lines): StockTransaction
{
    $test->tripoli ??= Warehouse::factory()->create(['code' => 'TRP', 'name' => 'Tripoli']);

    return $test->stock->dispatch($lines, $test->tripoli)->fresh();
}

it('lists the transfers leaving the warehouse that day for a transfer trip, never delivery notes', function () {
    $inTransit = tripTransfer($this, [$this->stock->line('BEANS', 2), $this->stock->line('ICE', 1)]);
    $received = tripTransfer($this, [$this->stock->line('ICE', 3)]);
    $line = (string) DB::table('stock_transaction_line')->where('transaction_id', $received->id)->value('id');
    app(PostingService::class)->receive($received, [$line => new ReceivedLine(3)], userWithRole('MANAGER', $this->tripoli));
    $note = dispatchedNote($this, [$this->stock->line('BEANS', 1)]);
    $today = CompanyTime::today()->toDateString();

    $transfers = TripNotes::candidates($this->stock->customer->id, $this->stock->warehouse->id, $today, tripType: Trip::TRANSFER);
    $notes = TripNotes::candidates($this->stock->customer->id, $this->stock->warehouse->id, $today);

    expect(array_column($transfers, 'id'))->toEqualCanonicalizing([(string) $inTransit->id, (string) $received->id])
        ->and($received->fresh()->status)->toBe('POSTED')
        // Where a transfer goes is its location.
        ->and(array_unique(array_column($transfers, 'location')))->toBe(['Tripoli'])
        ->and(collect($transfers)->firstWhere('id', (string) $inTransit->id)['storage'])->toBe(['AMBIENT' => 1, 'FROZEN' => 1])
        ->and(array_column($notes, 'id'))->toBe([(string) $note->id])
        // Nothing leaves Tripoli for this customer.
        ->and(TripNotes::candidates($this->stock->customer->id, $this->tripoli->id, $today, tripType: Trip::TRANSFER))->toBe([]);
});

it('saves a transfer trip from the form, and keeps what a trip carries fixed', function () {
    $transfer = tripTransfer($this, [$this->stock->line('BEANS', 2)]);
    $note = dispatchedNote($this, [$this->stock->line('ICE', 1)]);

    Livewire::actingAs($this->stock->user)->test(TripForm::class)
        ->call('chooseCustomer', $this->stock->customer->id)
        ->assertSee($note->doc_no)
        ->assertDontSee($transfer->doc_no)
        ->call('chooseType', Trip::TRANSFER)
        ->assertSee($transfer->doc_no)
        ->assertSee('Tripoli')
        ->assertSee('In transit')
        ->assertDontSee($note->doc_no)
        ->set('noteIds', [(string) $transfer->id])
        ->assertSee('1 transfer · Ambient: 1 item')
        ->set('driverId', $this->driver->id)
        ->set('cost', '250')
        ->call('save')
        ->assertHasNoErrors();

    $trip = Trip::query()->where('trip_type', Trip::TRANSFER)->firstOrFail();

    expect(array_column(TripNotes::onTrip($trip->id), 'id'))->toBe([(string) $transfer->id])
        ->and($transfer->fresh()->status)->toBe('DISPATCHED');

    // A Delivery note can't go on a transfer trip, nor a transfer on a delivery trip.
    $service = app(TripService::class);

    expect(fn () => $service->save(tripInput($this, [$note], ['type' => Trip::TRANSFER]), $this->stock->user))->toThrow(TripInvalid::class)
        ->and(fn () => $service->save(tripInput($this, [tripTransfer($this, [$this->stock->line('BEANS', 1)])]), $this->stock->user))->toThrow(TripInvalid::class)
        // A saved trip keeps what it carries.
        ->and(fn () => $service->save(tripInput($this, [$note]), $this->stock->user, $trip))->toThrow(TripInvalid::class, 'What a trip carries can’t be changed.');

    // Editing: the type is shown but can't be changed.
    Livewire::actingAs($this->stock->user)->test(TripForm::class, ['reference' => $trip->doc_no])
        ->assertSet('type', Trip::TRANSFER)
        ->call('chooseType', Trip::DELIVERY)
        ->assertSet('type', Trip::TRANSFER)
        ->assertSee('What a trip carries can’t be changed once it is saved.');
});

it('links a transfer and its trip both ways, and filters the list by what trips carry', function () {
    $transfer = tripTransfer($this, [$this->stock->line('BEANS', 2)]);
    $trip = app(TripService::class)->save(tripInput($this, [$transfer], ['type' => Trip::TRANSFER]), $this->stock->user);
    $delivery = app(TripService::class)->save(tripInput($this, [dispatchedNote($this, [$this->stock->line('ICE', 1)])]), $this->stock->user);

    $this->actingAs($this->stock->user)
        ->get(route('transfer.show', ['reference' => $transfer->doc_no]))
        ->assertOk()
        ->assertSee(route('trips.show', ['reference' => $trip->doc_no]));

    $this->actingAs($this->stock->user)
        ->get(route('trips.show', ['reference' => $trip->doc_no]))
        ->assertOk()
        ->assertSee('Transfers')
        ->assertSee(route('transfer.show', ['reference' => $transfer->doc_no]))
        ->assertSee('Tripoli');

    Livewire::actingAs($this->stock->user)->test(TripList::class)
        ->call('loadRows')
        ->assertSee($trip->doc_no)
        ->assertSee($delivery->doc_no)
        ->set('type', Trip::TRANSFER)
        ->assertSee($trip->doc_no)
        ->assertDontSee($delivery->doc_no)
        ->set('type', '')
        ->set('search', $transfer->doc_no)
        ->assertSee($trip->doc_no)
        ->assertDontSee($delivery->doc_no);
});
