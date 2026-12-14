<?php

use App\Livewire\Drafts\DraftForm;
use App\Livewire\Drafts\DraftPage;
use App\Mail\StorageGroupEmail;
use App\Models\CustomerStorageEmail;
use App\Models\StockDraft;
use App\Models\StockTransaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Stock\DocumentLine;
use App\Services\Stock\DraftInput;
use App\Services\Stock\DraftLineInput;
use App\Services\Stock\DraftService;
use App\Services\Stock\Exceptions\AlreadyProcessed;
use App\Services\Stock\Exceptions\InsufficientStock;
use App\Services\Stock\Exceptions\NotAllowed;
use App\Services\Stock\PostingService;
use App\Services\Stock\Reconciliation;
use App\Support\Deliveries\DeliveryNotePdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\Stock;

/*
 * A Delivery note still Confirmed (not dispatched) can be changed through its
 * Order's form by staff with stock.out.edit: the Order gets the new lines and
 * the note is written again from it, keeping its number. The stock stays
 * reserved throughout; nothing moves until it is delivered.
 */

beforeEach(function () {
    Mail::fake();
    $this->stock = Stock::create();
    // 40 Box of beans, 3 phones.
    $this->stock->post('IN', [$this->stock->line('BEANS', 40, 'BOX'), $this->stock->line('PHONE', 3, serials: ['SN-1', 'SN-2', 'SN-3'])]);
    $this->note = $this->stock->confirmOrder([$this->stock->line('BEANS', 10, 'BOX')]);
    $this->order = StockDraft::withoutGlobalScopes()->findOrFail($this->note->draft_id);
});

afterEach(function () {
    expect(Stock::ledgerMismatches())->toBe([])
        ->and(app(Reconciliation::class)->mismatches())->toBe([]);
});

/**
 * The Order's form as it would be submitted with these lines.
 *
 * @param  list<DocumentLine>  $lines
 */
function editedOrder(Stock $stock, StockDraft $order, array $lines, ?string $version = null, ?CarbonImmutable $delivery = null): DraftInput
{
    $keyed = [];
    foreach ($lines as $i => $line) {
        $keyed['r'.($i + 1)] = new DraftLineInput($line->productId, $line->unit, (string) $line->qty, $line->expiry, $line->serials, $line->batch);
    }

    return new DraftInput(
        'OUT', $stock->customer->id, (string) $order->customer_branch_id, $stock->warehouse->id,
        CarbonImmutable::parse($order->document_date), null, $keyed,
        version: $version, deliveryDate: $delivery ?? CarbonImmutable::parse($order->delivery_date), priority: 'NORMAL',
    );
}

/** A note's (or an Order's) lines: item code, unit, quantity, serials. */
function linesOf(string $table, string $key, string $id): array
{
    return DB::table($table.' as l')
        ->join('product as p', 'p.id', '=', 'l.product_id')
        ->join('unit as u', 'u.id', '=', 'l.unit_id')
        ->where('l.'.$key, $id)
        ->orderBy('l.line_no')
        ->get(['p.sku', 'u.code', 'l.qty_entered'])
        ->map(fn ($line) => [$line->sku, $line->code, (int) $line->qty_entered])
        ->all();
}

function editConfirmed(Stock $stock, StockDraft $order, array $lines, ?User $by = null): StockTransaction
{
    return app(DraftService::class)->editConfirmed($order, editedOrder($stock, $order, $lines), $by ?? $stock->user);
}

it('changes the note and its order together, keeps the number and keeps the stock reserved', function () {
    $number = $this->note->doc_no;

    $note = editConfirmed($this->stock, $this->order, [
        $this->stock->line('BEANS', 15, 'BOX'),
        $this->stock->line('PHONE', 2, serials: ['SN-1', 'SN-3']),
    ]);

    expect($note->doc_no)->toBe($number)
        ->and($note->status)->toBe('CONFIRMED')
        ->and(linesOf('stock_transaction_line', 'transaction_id', $note->id))->toBe([['BEANS', 'BOX', 15], ['PHONE', 'PC', 2]])
        ->and(linesOf('stock_draft_line', 'draft_id', $this->order->id))->toBe([['BEANS', 'BOX', 15], ['PHONE', 'PC', 2]])
        // All held by the note's lines; nothing by the Order's; nothing left stock.
        ->and($this->stock->reserved('BEANS'))->toBe(180.0)
        ->and($this->stock->reserved('PHONE'))->toBe(2.0)
        ->and(DB::table('stock_reservation')->whereNotNull('draft_line_id')->count())->toBe(0)
        ->and(DB::table('stock_movement')->where('transaction_id', $note->id)->count())->toBe(0)
        ->and($this->stock->balance('BEANS'))->toBe(480.0)
        ->and(DB::table('stock_transaction_line_serial as ls')->join('serial_number as s', 's.id', '=', 'ls.serial_id')
            ->join('stock_transaction_line as l', 'l.id', '=', 'ls.line_id')->where('l.transaction_id', $note->id)->orderBy('s.serial_no')->pluck('s.serial_no')->all())
        ->toBe(['SN-1', 'SN-3']);

    // Lowering it gives the rest back; delivering posts the new quantities.
    $note = editConfirmed($this->stock, $this->order, [$this->stock->line('BEANS', 4, 'BOX')]);
    expect($this->stock->reserved('BEANS'))->toBe(48.0)
        ->and($this->stock->reserved('PHONE'))->toBe(0.0);

    app(PostingService::class)->dispatchDelivery($note, $this->stock->user);
    app(PostingService::class)->deliver($note, Stock::deliveredInFull($note), $this->stock->user);

    expect($this->stock->balance('BEANS'))->toBe(432.0)
        ->and($this->stock->reserved('BEANS'))->toBe(0.0)
        ->and(DB::table('audit_log')->where('entity', 'stock_transaction')->where('entity_id', $note->id)->where('action', 'UPDATE')->count())->toBe(2);
});

it('follows the delivery date onto the note', function () {
    $delivery = CarbonImmutable::parse($this->order->delivery_date)->addDays(3);

    app(DraftService::class)->editConfirmed($this->order, editedOrder($this->stock, $this->order, [$this->stock->line('BEANS', 10, 'BOX')], delivery: $delivery), $this->stock->user);

    expect(CarbonImmutable::parse($this->note->fresh()->document_date)->toDateString())->toBe($delivery->toDateString());
});

it('changes nothing when the new lines need more than is available', function () {
    // 40 Box in stock, 10 on the note: it may grow to 40, not 41.
    expect(fn () => editConfirmed($this->stock, $this->order, [$this->stock->line('BEANS', 41, 'BOX')]))
        ->toThrow(InsufficientStock::class);

    expect(linesOf('stock_transaction_line', 'transaction_id', $this->note->id))->toBe([['BEANS', 'BOX', 10]])
        ->and(linesOf('stock_draft_line', 'draft_id', $this->order->id))->toBe([['BEANS', 'BOX', 10]])
        ->and($this->stock->reserved('BEANS'))->toBe(120.0);

    editConfirmed($this->stock, $this->order, [$this->stock->line('BEANS', 40, 'BOX')]);
    expect($this->stock->reserved('BEANS'))->toBe(480.0);
});

it('refuses a note that was dispatched, delivered or cancelled', function () {
    app(PostingService::class)->dispatchDelivery($this->note, $this->stock->user);

    expect(fn () => editConfirmed($this->stock, $this->order, [$this->stock->line('BEANS', 5, 'BOX')]))
        ->toThrow(AlreadyProcessed::class);

    $other = $this->stock->confirmOrder([$this->stock->line('BEANS', 1, 'BOX')]);
    app(PostingService::class)->cancel($other, $this->stock->user, 'Customer changed their mind');

    expect(fn () => editConfirmed($this->stock, StockDraft::withoutGlobalScopes()->findOrFail($other->draft_id), [$this->stock->line('BEANS', 2, 'BOX')]))
        ->toThrow(AlreadyProcessed::class, __('deliveries.errors.cancelled'));
});

it('is only for staff holding stock.out.edit in the note’s warehouse', function () {
    $line = [$this->stock->line('BEANS', 5, 'BOX')];

    // Dispatch and confirm orders, but not edit.
    $operator = userWithPermissions($this->stock->warehouse, ['stock.out.view', 'stock.out.create', 'draft.out.view', 'draft.out.create', 'draft.out.confirm']);
    expect(fn () => editConfirmed($this->stock, $this->order, $line, $operator))->toThrow(NotAllowed::class);

    // A customer user, even with the permission.
    $portal = userWithPermissions($this->stock->warehouse, ['stock.out.view', 'stock.out.edit', 'draft.out.view', 'draft.out.create']);
    $portal->forceFill(['customer_id' => $this->stock->customer->id])->save();
    expect(fn () => editConfirmed($this->stock, $this->order, $line, $portal->fresh()))->toThrow(NotAllowed::class);

    // The permission, but in another warehouse.
    $elsewhere = userWithPermissions(Warehouse::factory()->create(), ['stock.out.view', 'stock.out.edit']);
    expect(fn () => editConfirmed($this->stock, $this->order, $line, $elsewhere))->toThrow(NotAllowed::class);

    expect($this->stock->reserved('BEANS'))->toBe(120.0);

    $editor = userWithPermissions($this->stock->warehouse, ['stock.out.view', 'stock.out.edit']);
    editConfirmed($this->stock, $this->order, $line, $editor);
    expect($this->stock->reserved('BEANS'))->toBe(60.0);
});

it('refuses another customer, warehouse or branch, and a stale form', function () {
    $stale = editedOrder($this->stock, $this->order, [$this->stock->line('BEANS', 5, 'BOX')], version: '2000-01-01 00:00:00+00');

    expect(fn () => app(DraftService::class)->editConfirmed($this->order, $stale, $this->stock->user))
        ->toThrow(AlreadyProcessed::class);

    $moved = new DraftInput('OUT', $this->stock->customer->id, (string) $this->order->customer_branch_id, Warehouse::factory()->create()->id,
        CarbonImmutable::today(), null, ['r1' => new DraftLineInput($this->stock->id('BEANS'), 'BOX', '5')], deliveryDate: CarbonImmutable::today(), priority: 'NORMAL');

    expect(fn () => app(DraftService::class)->editConfirmed($this->order, $moved, $this->stock->user))
        ->toThrow(NotAllowed::class);
});

it('sends the customer’s storage emails the updated note, only when something changed', function () {
    $this->stock->items['BEANS']->update(['storage_status' => 'AMBIENT']);
    CustomerStorageEmail::create(['customer_id' => $this->stock->customer->id, 'email' => 'dry@wh.test', 'storage_statuses' => ['AMBIENT']]);

    editConfirmed($this->stock, $this->order, [$this->stock->line('BEANS', 10, 'BOX')]);
    Mail::assertNothingQueued();

    editConfirmed($this->stock, $this->order, [$this->stock->line('BEANS', 12, 'BOX')]);
    Mail::assertQueued(StorageGroupEmail::class, fn (StorageGroupEmail $mail) => $mail->hasTo('dry@wh.test') && $mail->updated && $mail->transactionId === $this->note->id);
    expect(Mail::queued(StorageGroupEmail::class))->toHaveCount(1)
        ->and(Mail::queued(StorageGroupEmail::class)->first()->envelope()->subject)
        ->toBe(__('deliveries.storage_mail.updated_subject', ['title' => DeliveryNotePdf::title($this->note->id)]));
});

it('edits through the order form from the note, with the note’s own stock available', function () {
    $this->actingAs($this->stock->user)
        ->get(route('delivery-note.show', $this->note->doc_no))
        ->assertSee(route('delivery-note.edit', $this->note->doc_no));

    $form = Livewire::actingAs($this->stock->user)->test(DraftForm::class, ['type' => 'OUT', 'note' => $this->note->doc_no])
        ->assertSee(__('deliveries.edit.title', ['reference' => $this->note->doc_no]))
        ->assertSee(__('deliveries.edit.save'))
        ->assertDontSee(__('drafts.actions.save_and_confirm'));
    [$row] = array_keys($form->get('lines'));

    // 40 Box in stock, all of it the note's to take: 40 is fine, 41 is not.
    $form->set("lines.$row.qty", '40')->assertDontSee(e(__('transactions.form.errors.not_enough', ['qty' => '40 Box'])));
    $form->set("lines.$row.qty", '41')->assertSee(e(__('transactions.form.errors.not_enough', ['qty' => '40 Box'])));

    // The warehouse can't be switched here.
    $warehouse = Warehouse::factory()->create();
    $this->stock->user->warehouses()->attach($warehouse->id);
    $form->call('chooseWarehouse', $warehouse->id)->assertSet('warehouseId', $this->stock->warehouse->id);

    $form->set("lines.$row.qty", '25')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('delivery-note.show', $this->note->doc_no));

    expect(linesOf('stock_transaction_line', 'transaction_id', $this->note->id))->toBe([['BEANS', 'BOX', 25]])
        ->and($this->stock->reserved('BEANS'))->toBe(300.0);

    // The Order page leads to the same page while the note is Confirmed.
    Livewire::actingAs($this->stock->user)->test(DraftPage::class, ['type' => 'OUT', 'reference' => $this->order->doc_no])
        ->assertSee(route('delivery-note.edit', $this->note->doc_no));
});

it('does not open the edit page without the permission or once dispatched', function () {
    $operator = userWithPermissions($this->stock->warehouse, ['stock.out.view', 'stock.out.create', 'draft.out.view', 'draft.out.confirm']);

    $this->actingAs($operator)->get(route('delivery-note.edit', $this->note->doc_no))->assertForbidden();
    $this->actingAs($operator)->get(route('delivery-note.show', $this->note->doc_no))
        ->assertOk()
        ->assertDontSee(route('delivery-note.edit', $this->note->doc_no));

    app(PostingService::class)->dispatchDelivery($this->note, $this->stock->user);

    $this->actingAs($this->stock->user)->get(route('delivery-note.edit', $this->note->doc_no))->assertForbidden();
    $this->actingAs($this->stock->user)->get(route('delivery-note.show', $this->note->doc_no))
        ->assertDontSee(route('delivery-note.edit', $this->note->doc_no));
});
