<?php

use App\Livewire\Pallets\MovementForm;
use App\Livewire\Pallets\MovementList;
use App\Livewire\Pallets\MovementPage;
use App\Livewire\Pallets\OpeningForm;
use App\Models\Customer;
use App\Models\PalletMovement;
use App\Models\Warehouse;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Support\CompanyTime;
use App\Support\Format;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovements;
use App\Support\Pallets\PalletScope;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Exports;
use Tests\Support\Stock;

/*
 * The daily tracker's screens: Movements list, New / Edit movement with its
 * live balance, the movement's page with Delete, and Set opening.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    $this->user = $this->stock->user;
    startIn($this->user, $this->stock->warehouse);
    $this->scope = new PalletScope($this->stock->warehouse->id, $this->stock->customer->id, 'FROZEN');
    $this->first = CompanyTime::today()->subMonthNoOverflow()->startOfMonth();
});

/** An operation header with a known number, dated today. */
function pageDocument(object $test, string $type, string $status, string $number, ?Warehouse $from = null, ?Warehouse $to = null): string
{
    return (string) DB::table('stock_transaction')->insertGetId([
        'doc_no' => $number, 'transaction_type' => $type, 'status' => $status,
        'warehouse_id' => ($from ?? $test->stock->warehouse)->id, 'to_warehouse_id' => $to?->id,
        'customer_id' => $test->stock->customer->id, 'document_date' => CompanyTime::today()->toDateString(), 'created_by' => $test->user->id,
    ], 'id');
}

function pageOpening(object $test, int $pallets, ?PalletScope $scope = null): PalletMovement
{
    return app(PalletLedgerService::class)->setOpening($scope ?? $test->scope, $test->first, (string) $pallets, $test->user);
}

function pageMovement(object $test, string $type, string $document, int $pallets, int $day = 5): PalletMovement
{
    return app(PalletLedgerService::class)->record(new PalletMovementInput(
        customerId: $test->scope->customerId, warehouseId: $test->scope->warehouseId, storageStatus: 'FROZEN',
        date: $test->first->addDays($day - 1), type: $type, transactionId: $document, pallets: (string) $pallets,
    ), $test->user);
}

/** The New movement form with the header filled in. */
function movementForm(object $test, string $direction = 'IN')
{
    return Livewire::actingAs($test->user)->test(MovementForm::class)
        ->set('customerId', $test->scope->customerId)
        ->set('storageStatus', 'FROZEN')
        ->set('direction', $direction);
}

describe('form', function () {
    it('starts on the default warehouse, today, a receipt, and saves a movement', function () {
        pageOpening($this, 10);
        $receipt = pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901');

        movementForm($this)
            ->assertSet('warehouseId', $this->stock->warehouse->id)
            ->assertSet('date', CompanyTime::today()->toDateString())
            ->assertSet('type', 'RECEIPT')
            ->assertSee('REC-ACME-2026-000901')
            ->assertViewHas('valid', false)
            ->set('transactionIds', [$receipt])
            ->set('pallets', '6')
            ->set('looseBoxes', '1,200')
            ->set('palletsWrapped', '6')
            ->assertViewHas('valid', true)
            ->assertSeeHtml('data-balance-opening>10<')
            ->assertSeeHtml('data-balance-in>+6<')
            ->assertViewHas('balance', fn (array $balance) => $balance['closing'] === 10)
            ->assertViewHas('effect', 6)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $saved = PalletMovement::where('movement_type', 'RECEIPT')->sole();
        expect([$saved->pallets, $saved->loose_boxes, $saved->pallets_wrapped, $saved->transactionIds()[0]])->toBe([6, 1200, 6, $receipt])
            ->and(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(16);
    });

    it('says what is available and keeps Save off when more would go out', function () {
        pageOpening($this, 4);
        $note = pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000901');
        $message = __('tracker.errors.not_enough', ['available' => '4', 'warehouse' => 'Beirut Main', 'date' => Format::date(CompanyTime::today())]);

        movementForm($this, 'OUT')
            ->assertSet('type', 'DELIVERY')
            ->set('transactionIds', [$note])
            ->assertViewHas('available', 4)
            ->set('pallets', '5')
            ->assertSee($message)
            ->assertViewHas('valid', false)
            ->call('save')
            ->assertHasErrors('pallets')
            ->set('pallets', '4')
            ->assertHasNoErrors()
            ->assertViewHas('valid', true);

        expect(PalletMovement::where('movement_type', 'DELIVERY')->count())->toBe(0);
    });

    it('asks for the opening first, with a link only for who may set it', function () {
        pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901');
        $link = 'href="'.PalletMovements::route('opening').'"';

        movementForm($this)->assertSeeHtml('data-opening-missing')->assertSeeHtml($link)->assertViewHas('balance', null)->assertViewHas('valid', false);

        $this->user = userWithRole('OPERATOR', $this->stock->warehouse);
        movementForm($this)->assertSeeHtml('data-opening-missing')->assertDontSeeHtml($link)->assertSee(__('tracker.form.ask_opening'));
    });

    it('offers only operations that fit, and drops the picked one when the header changes', function () {
        pageOpening($this, 10);
        $receipt = pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901');
        pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000902');
        pageDocument($this, 'OUT', 'CONFIRMED', 'DN-ACME-2026-000901');
        pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000902');

        movementForm($this)
            ->set('documentSearch', '902')
            ->assertSee('REC-ACME-2026-000902')->assertDontSee('REC-ACME-2026-000901')
            ->set('documentSearch', '')
            ->set('transactionIds', [$receipt])
            ->set('direction', 'OUT')
            ->assertSet('transactionIds', [])
            ->assertSee('DN-ACME-2026-000902')->assertDontSee('DN-ACME-2026-000901')->assertDontSee('REC-ACME-2026-000902');
    });

    it('lists the chosen day\'s operations and says which movement has the others', function () {
        pageOpening($this, 10);
        $counted = pageDocument($this, 'OUT', 'POSTED', 'DN-ACME-2026-000911');
        pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000912');
        $movement = pageMovement($this, 'DELIVERY', $counted, 2);

        movementForm($this, 'OUT')
            ->assertSeeHtml('data-documents-day')
            ->assertSeeHtml('data-linked')
            ->assertSee(__('tracker.form.in_movement_of', ['date' => Format::date($movement->movement_date)]))
            ->assertSee(PalletMovements::route('show', $movement->id))
            ->set('date', CompanyTime::today()->subDay()->toDateString())
            ->assertDontSee('DN-ACME-2026-000912')->assertDontSeeHtml('data-linked')
            ->assertSee(__('tracker.form.no_documents_day_title', ['date' => Format::date(CompanyTime::today()->subDay())]))
            ->set('documentSearch', '912')
            ->assertSee('DN-ACME-2026-000912');
    });

    it('warns about another date and an unmatched transfer without blocking', function () {
        $riyadh = Warehouse::factory()->create(['name' => 'Riyadh']);
        pageOpening($this, 10);
        $transfer = pageDocument($this, 'TRANSFER', 'DISPATCHED', 'TRF-ACME-2026-000901', to: $riyadh);

        movementForm($this, 'OUT')
            ->set('type', 'TRANSFER_OUT')
            ->assertSee(__('tracker.form.to', ['warehouse' => 'Riyadh']))
            ->set('date', $this->first->addDays(3)->toDateString())
            ->set('transactionIds', [$transfer])
            ->set('pallets', '2')
            ->assertSee(__('tracker.form.other_date', ['reference' => 'TRF-ACME-2026-000901', 'date' => Format::date(CompanyTime::today())]))
            ->assertSee(__('tracker.transfer_problems.in_missing'))
            ->assertViewHas('valid', true)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($this->user)->test(MovementPage::class, ['movement' => PalletMovement::where('movement_type', 'TRANSFER_OUT')->sole()->id])
            ->assertSee(__('tracker.transfer_problems.in_missing'))
            ->assertSee('Riyadh');
    });

    it('refuses future dates, closed months and dates before the opening as they are chosen', function () {
        pageOpening($this, 10);
        $before = $this->first->subDay()->toDateString();
        $closed = fn ($day) => __('tracker.errors.month_closed', ['month' => Format::month($day), 'warehouse' => 'Beirut Main']);

        $form = movementForm($this)
            ->set('date', CompanyTime::today()->addDay()->toDateString())->assertSee(__('tracker.errors.future_date'))
            ->set('date', $before)->assertSee(__('tracker.errors.before_opening', ['date' => Format::date($this->first)]))
            ->set('date', '')->assertViewHas('valid', false);

        // A closed month locks the ones before it too.
        app(PalletLedgerService::class)->closeMonth($this->stock->warehouse->id, $this->first, $this->user);
        $form->set('date', $this->first->addDays(2)->toDateString())->assertSee($closed($this->first))
            ->set('date', $before)->assertSee($closed($this->first->subDay()));
    });

    it('takes wrapping and overtime only with pallets or boxes', function () {
        movementForm($this)
            ->assertSeeHtmlInOrder(['id="field-overtime"', 'disabled'])
            ->assertViewHas('hasGoods', false)
            ->set('looseBoxes', '3')
            ->assertViewHas('hasGoods', true)
            ->set('overtime', '1.5')
            ->assertSee(__('tracker.errors.whole_number', ['max' => '999,999']));
    });

    it('needs pallets or boxes, either one, and saves boxes alone', function () {
        pageOpening($this, 10);
        $receipt = pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000921');
        $message = __('tracker.errors.pallets_or_boxes');

        $form = movementForm($this)->set('transactionIds', [$receipt])
            ->assertSeeHtml('data-either-hint')
            ->call('save')
            ->assertHasErrors(['pallets'])->assertNoRedirect()
            // Both fields say it, so Pallets doesn't look like the only required one.
            ->assertSeeHtmlInOrder(['id="field-pallets"', e($message), 'id="field-looseBoxes"', e($message)])
            ->set('looseBoxes', '4')
            ->assertHasNoErrors()
            ->assertDontSee($message)
            ->call('save')
            ->assertHasNoErrors();

        $saved = PalletMovement::where('movement_type', 'RECEIPT')->sole();
        expect([$saved->pallets, $saved->loose_boxes])->toBe([0, 4])
            ->and(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(10);
        $form->assertRedirect(PalletMovements::route('show', $saved->id));
    });

    it('keeps the header for the next movement with "Save and add another"', function () {
        pageOpening($this, 10);
        $first = pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901');
        $second = pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000902');

        $form = movementForm($this)->set('transactionIds', [$first])->set('pallets', '2')->call('saveAndAdd')
            ->assertHasNoErrors()->assertNoRedirect()->assertDispatched('movement-added')
            ->assertSet('customerId', $this->scope->customerId)->assertSet('storageStatus', 'FROZEN')
            ->assertSet('transactionIds', [])->assertSet('pallets', '')->assertSet('unsaved', false)
            // No longer offered; shown as already in the tracker instead.
            ->assertViewHas('documents', fn (array $rows) => ! in_array($first, array_column($rows, 'id'), true))
            ->assertViewHas('linked', fn (array $rows) => array_column($rows, 'id') === [$first]);

        $form->set('transactionIds', [$second])->set('pallets', '3')->call('save')->assertHasNoErrors();
        expect(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(15);
    });

    it('edits a movement: its own pallets count as available, the balance is shown without them', function () {
        pageOpening($this, 5);
        $movement = pageMovement($this, 'DELIVERY', pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000901'), 5);

        Livewire::actingAs($this->user)->test(MovementForm::class, ['movement' => $movement->id])
            ->assertSet('pallets', '5')->assertSet('direction', 'OUT')
            ->assertSee('DN-ACME-2026-000901')
            ->assertViewHas('available', 5)
            ->assertViewHas('balance', ['opening' => 5, 'in' => 0, 'out' => 0, 'adjusted' => 0, 'closing' => 5])
            ->set('pallets', '3')
            ->call('save')->assertHasNoErrors()->assertRedirect(PalletMovements::route('show', $movement->id));

        expect($movement->fresh()->pallets)->toBe(3);
    });

    it('asks before leaving with unsaved entries', function () {
        movementForm($this)->assertSet('unsaved', true)
            ->call('leave', PalletMovements::route())
            ->assertSee(__('tracker.leave.title_new'));
    });
});

describe('opening', function () {
    it('asks first, then saves the pallets of a customer, warehouse and storage status', function () {
        Livewire::actingAs($this->user)->test(OpeningForm::class)
            ->assertSet('date', CompanyTime::today()->startOfMonth()->toDateString())
            ->set('customerId', $this->scope->customerId)->set('storageStatus', 'FROZEN')
            ->assertViewHas('valid', false)
            ->set('pallets', '0')
            ->assertViewHas('valid', true)
            ->call('save')
            ->assertSee(__('tracker.opening.confirm_title', ['pallets' => '0']))
            ->tap(fn () => expect(PalletMovement::count())->toBe(0))
            ->call('runConfirmed')
            ->assertHasNoErrors()->assertRedirect();

        expect(PalletLedger::opening($this->scope)?->pallets)->toBe(0);
    });

    it('shows the opening that is already set instead', function () {
        $opening = pageOpening($this, 7);

        Livewire::actingAs($this->user)->test(OpeningForm::class)
            ->set('customerId', $this->scope->customerId)->set('storageStatus', 'FROZEN')->set('pallets', '9')
            ->assertSeeHtml('data-opening-exists')
            ->assertSeeHtml('href="'.PalletMovements::route('show', $opening->id).'"')
            ->assertViewHas('valid', false);
    });
});

describe('list and page', function () {
    it('lists movements newest first and filters them', function () {
        pageOpening($this, 10);
        pageMovement($this, 'RECEIPT', pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901'), 5, 3);
        pageMovement($this, 'DELIVERY', pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000901'), 4, 6);
        $rows = fn ($list) => array_column($list->viewData('rows')->items(), 'pallets');
        $list = Livewire::actingAs($this->user)->test(MovementList::class);

        expect($rows($list))->toBe(['-4', '+5', '+10'])
            ->and($rows($list->set('type', 'RECEIPT')))->toBe(['+5'])
            ->and($rows($list->set('type', '')->set('search', 'dn-acme')))->toBe(['-4'])
            ->and($rows($list->set('search', '')->set('dateFrom', $this->first->addDays(1)->toDateString())->set('dateTo', $this->first->addDays(3)->toDateString())))->toBe(['+5'])
            ->and($rows($list->call('resetFilters')->set('storage', 'AMBIENT')))->toBe([])
            ->and($rows($list->set('storage', '')->set('customer', Customer::factory()->create()->id)))->toBe([]);
    });

    it('exports what the list shows, pallets as numbers', function () {
        pageOpening($this, 120);
        pageMovement($this, 'DELIVERY', pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000901'), 4);
        $file = Exports::fromDownload(Livewire::actingAs($this->user)->test(MovementList::class)->call('export', 'xlsx'));
        [$header, $rows] = Exports::xlsxContent($file['content']);
        $pallets = array_search(__('tracker.fields.pallets'), $header, true);

        expect(array_column($rows, $pallets))->toBe([-4, 120])
            ->and($rows[0])->toContain('DN-ACME-2026-000901', 'Acme Foods', __('tracker.types.DELIVERY'));
    });

    it('shows the order a delivery note came from, a link for who may open orders', function () {
        pageOpening($this, 10);
        $this->stock->post('IN', [$this->stock->line('BEANS', 960)]);
        $note = $this->stock->deliver([$this->stock->line('BEANS', 12)]);
        $order = (string) DB::table('stock_draft')->where('id', $note->draft_id)->value('doc_no');
        $movement = pageMovement($this, 'DELIVERY', $note->id, 3);
        $orderUrl = route('orders.show', $order);

        Livewire::actingAs($this->user)->test(MovementPage::class, ['movement' => $movement->id])
            ->assertSeeInOrder([$note->doc_no, __('tracker.fields.from_order'), $order])->assertDontSee('· '.__('tracker.fields.from_order'))
            // On the note's own line, not a row of its own.
            ->assertSeeHtmlInOrder(['<dd', e($note->doc_no), 'data-summary-extra', e($order), '</dd>'])
            ->assertSee($orderUrl);

        $viewer = userWithPermissions($this->stock->warehouse, ['pallet.view', 'stock.out.view']);
        Livewire::actingAs($viewer)->test(MovementPage::class, ['movement' => $movement->id])
            ->assertSee($order)
            ->assertDontSee($orderUrl);
    });

    it('deletes with a reason, and says why when it can\'t', function () {
        pageOpening($this, 0);
        $in = pageMovement($this, 'RECEIPT', pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901'), 5, 3);
        $out = pageMovement($this, 'DELIVERY', pageDocument($this, 'OUT', 'DISPATCHED', 'DN-ACME-2026-000901'), 5, 6);
        $delete = fn (PalletMovement $movement) => Livewire::actingAs($this->user)->test(MovementPage::class, ['movement' => $movement->id])
            ->call('askDelete')->call('runConfirmed')->assertHasErrors('confirmReason')
            ->set('confirmReason', 'Entered twice')->call('runConfirmed');

        $delete($in)->assertNoRedirect();
        expect($in->fresh()->isDeleted())->toBeFalse();

        $delete($out)->assertRedirect(PalletMovements::route());
        expect($out->fresh()->delete_reason)->toBe('Entered twice');
        $this->actingAs($this->user)->get(PalletMovements::route('show', $out->id))->assertNotFound();
    });

    it('offers no change in a closed month or for an opening', function () {
        $opening = pageOpening($this, 5);
        $movement = pageMovement($this, 'RECEIPT', pageDocument($this, 'IN', 'POSTED', 'REC-ACME-2026-000901'), 5);
        $page = fn (PalletMovement $row) => Livewire::actingAs($this->user)->test(MovementPage::class, ['movement' => $row->id]);

        $page($opening)->assertViewHas('canEdit', false)->assertViewHas('canDelete', true);
        $page($movement)->assertViewHas('canEdit', true)->assertSee('REC-ACME-2026-000901');

        app(PalletLedgerService::class)->closeMonth($this->stock->warehouse->id, $this->first, $this->user);
        $page($movement)->assertViewHas('canEdit', false)->assertViewHas('canDelete', false)->assertSee(__('tracker.details.month_closed'));
        $this->get(PalletMovements::route('edit', $movement->id))->assertForbidden();
    });
});

it('opens only with the permission, in the user\'s warehouses', function () {
    $opening = pageOpening($this, 5);
    $status = fn ($user) => collect(['', 'create', 'opening', 'show', 'edit'])
        ->map(fn (string $page) => $this->actingAs($user)->get(PalletMovements::route($page, in_array($page, ['show', 'edit'], true) ? $opening->id : null))->status())->all();

    expect($status($this->user))->toBe([200, 200, 200, 200, 403])
        ->and($status(userWithRole('OPERATOR', $this->stock->warehouse)))->toBe([200, 200, 403, 200, 403])
        ->and($status(userWithRole('AUDITOR', $this->stock->warehouse)))->toBe([200, 403, 403, 200, 403])
        ->and($status(userWithRole('CUSTOMER', $this->stock->warehouse)))->toBe([403, 403, 403, 403, 403])
        ->and($status(userWithRole('MANAGER', Warehouse::factory()->create())))->toBe([200, 200, 200, 404, 404]);
});

it('says everything in each language', function (string $locale) {
    $this->user->update(['preferred_lang' => $locale]);
    app()->setLocale($locale);
    $opening = pageOpening($this, 5);

    foreach (['', 'create', 'opening', 'show'] as $page) {
        $this->actingAs($this->user)->get(PalletMovements::route($page, $page === 'show' ? $opening->id : null))
            ->assertOk()->assertDontSee('tracker.');
    }

    $keys = fn (string $lang) => array_keys(Arr::dot(require lang_path("$lang/tracker.php")));
    expect($keys($locale))->toBe($keys('en'));
})->with(['en', 'ar', 'fr']);

it('shows tracker changes in the audit log', function () {
    pageOpening($this, 5);

    $this->actingAs($this->user)->get(route('reports.show', 'audit-log'))->assertOk()
        ->assertSee(__('reports.audit_log.entities.pallet_movement'))
        ->assertSee(__('reports.audit_log.fields.movement_date'));
});
