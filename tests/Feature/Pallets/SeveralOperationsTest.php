<?php

use App\Livewire\Pallets\MovementForm;
use App\Livewire\Pallets\MovementPage;
use App\Livewire\Reports\ReportPage;
use App\Models\PalletMovement;
use App\Models\Warehouse;
use App\Services\Pallets\Exceptions\PalletDocumentInvalid;
use App\Services\Pallets\Exceptions\PalletDocumentTaken;
use App\Services\Pallets\Exceptions\PalletEntryInvalid;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Support\CompanyTime;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletScope;
use App\Support\Pallets\TransferMatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Stock;

/*
 * A daily tracker movement may belong to several operations ticked together
 * (three Delivery notes on one truck): one movement, its pallets their total.
 * Each operation is still counted once per type, warehouse and storage
 * status, and transfers counted together are matched as a group.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    $this->user = $this->stock->user;
    startIn($this->user, $this->stock->warehouse);
    $this->jeddah = $this->stock->warehouse;
    $this->riyadh = Warehouse::factory()->create(['name' => 'Riyadh']);
    $this->user->warehouses()->attach($this->riyadh);
    $this->user = $this->user->fresh();
    $this->service = app(PalletLedgerService::class);
    $this->day = CompanyTime::today()->startOfMonth()->subMonth()->addDays(4);
    $this->scope = fn (Warehouse $warehouse) => new PalletScope($warehouse->id, $this->stock->customer->id, 'FROZEN');
    $this->service->setOpening(($this->scope)($this->jeddah), $this->day->subDays(4), '50', $this->user);
    $this->service->setOpening(($this->scope)($this->riyadh), $this->day->subDays(4), '0', $this->user);

    $number = 0;
    $this->document = function (string $type, ?Warehouse $to = null, ?Warehouse $from = null) use (&$number): string {
        return (string) DB::table('stock_transaction')->insertGetId([
            'doc_no' => sprintf('%s-ACME-2026-%06d', ['IN' => 'REC', 'OUT' => 'DN', 'TRANSFER' => 'TRF'][$type], 700 + ++$number),
            'transaction_type' => $type, 'status' => 'POSTED', 'warehouse_id' => ($from ?? $this->jeddah)->id, 'to_warehouse_id' => $to?->id,
            'customer_id' => $this->stock->customer->id, 'document_date' => $this->day->toDateString(), 'created_by' => $this->user->id,
        ], 'id');
    };
    $this->record = fn (string $type, array $operations, int $pallets, ?Warehouse $warehouse = null, ?CarbonImmutable $date = null, array $extra = []) => $this->service->record(new PalletMovementInput(
        customerId: $this->stock->customer->id, warehouseId: ($warehouse ?? $this->jeddah)->id, storageStatus: 'FROZEN', date: $date ?? $this->day,
        type: $type, transactionId: null, pallets: (string) $pallets, looseBoxes: (string) ($extra['boxes'] ?? ''), transactionIds: $operations,
    ), $this->user);
});

it('saves one movement for several operations, with their total', function () {
    $notes = [($this->document)('OUT'), ($this->document)('OUT'), ($this->document)('OUT')];

    $movement = ($this->record)('DELIVERY', $notes, 12, extra: ['boxes' => 30]);

    expect($movement->transactionIds())->toBe($notes)
        ->and(PalletMovement::count())->toBe(3)
        ->and(PalletLedger::balanceOn(($this->scope)($this->jeddah), $this->day))->toBe(38);

    Livewire::actingAs($this->user)->test(MovementPage::class, ['movement' => $movement->id])
        ->assertSee('DN-ACME-2026-000701')->assertSee('DN-ACME-2026-000703')
        ->assertSee(__('tracker.types.DELIVERY').' · DN-ACME-2026-000701, DN-ACME-2026-000702, DN-ACME-2026-000703');
    expect(json_decode(DB::table('audit_log')->where('entity', 'pallet_movement')->where('entity_id', $movement->id)->value('after_data'), true)['doc_no'])
        ->toBe('DN-ACME-2026-000701, DN-ACME-2026-000702, DN-ACME-2026-000703');
});

it('still counts each operation once per type, warehouse and storage status', function () {
    [$a, $b, $c] = [($this->document)('OUT'), ($this->document)('OUT'), ($this->document)('OUT')];
    ($this->record)('DELIVERY', [$a, $b], 4);

    expect(fn () => ($this->record)('DELIVERY', [$c, $b], 2))->toThrow(PalletDocumentTaken::class)
        ->and(PalletMovement::where('movement_type', 'DELIVERY')->count())->toBe(1);

    // The database too.
    $movement = PalletMovement::where('movement_type', 'DELIVERY')->sole();
    // (Rolled back with the failed insert: a movement left without operations would fail the next check.)
    expect(fn () => DB::transaction(function () use ($a) {
        $other = DB::table('pallet_movement')->insertGetId([
            'warehouse_id' => $this->jeddah->id, 'customer_id' => $this->stock->customer->id, 'storage_status' => 'FROZEN',
            'movement_date' => $this->day->toDateString(), 'movement_type' => 'DELIVERY', 'pallets' => 1, 'created_by' => $this->user->id,
        ], 'id');
        DB::table('pallet_movement_operation')->insert(['movement_id' => $other, 'transaction_id' => $a]);
    }))->toThrow(QueryException::class, 'uq_pallet_movement_doc');

    // Deleting the movement frees them.
    $this->service->delete($movement, 'Wrong truck', $this->user);
    ($this->record)('DELIVERY', [$a, $b, $c], 6);
    expect(PalletMovement::active()->where('movement_type', 'DELIVERY')->count())->toBe(1);
});

it('changes the operations of a movement on edit', function () {
    [$a, $b, $c] = [($this->document)('IN'), ($this->document)('IN'), ($this->document)('IN')];
    $movement = ($this->record)('RECEIPT', [$a, $b], 10);

    $this->service->update($movement, new PalletMovementInput($this->stock->customer->id, $this->jeddah->id, 'FROZEN', $this->day, 'RECEIPT', null, '12', transactionIds: [$b, $c]), $this->user);

    expect($movement->transactionIds())->toBe([$b, $c])
        ->and(PalletLedger::balanceOn(($this->scope)($this->jeddah), $this->day))->toBe(62);
    // $a is free again.
    ($this->record)('RECEIPT', [$a], 1);
});

it('refuses a movement without an operation, in the database too', function () {
    expect(fn () => ($this->record)('RECEIPT', [], 3))->toThrow(PalletEntryInvalid::class);

    expect(fn () => DB::transaction(function () {
        DB::table('pallet_movement')->insert([
            'warehouse_id' => $this->jeddah->id, 'customer_id' => $this->stock->customer->id, 'storage_status' => 'FROZEN',
            'movement_date' => $this->day->toDateString(), 'movement_type' => 'RECEIPT', 'pallets' => 3, 'created_by' => $this->user->id,
        ]);
        DB::statement('SET CONSTRAINTS trg_check_pallet_operations IMMEDIATE');
    }))->toThrow(QueryException::class, 'Pallet document required');
});

it('counts transfers together only when they go to the same warehouse', function () {
    $dammam = Warehouse::factory()->create(['name' => 'Dammam']);

    expect(fn () => ($this->record)('TRANSFER_OUT', [($this->document)('TRANSFER', $this->riyadh), ($this->document)('TRANSFER', $dammam)], 5))
        ->toThrow(PalletDocumentInvalid::class, __('tracker.errors.transfers_one_destination'));
});

it('matches transfers counted together as a group', function () {
    [$t1, $t2, $t3] = [($this->document)('TRANSFER', $this->riyadh), ($this->document)('TRANSFER', $this->riyadh), ($this->document)('TRANSFER', $this->riyadh)];

    // Out together on one truck; in counted one by one at Riyadh.
    $out = ($this->record)('TRANSFER_OUT', [$t1, $t2], 12);
    expect($out->other_warehouse_id)->toBe($this->riyadh->id)
        ->and(TransferMatch::for($t1)['problem'])->toBe(TransferMatch::IN_MISSING);

    ($this->record)('TRANSFER_IN', [$t1], 5, $this->riyadh, $this->day->addDay());
    expect(TransferMatch::for($t2))->toBe(['statuses' => ['FROZEN' => ['out' => 12, 'in' => 5]], 'problem' => TransferMatch::PALLETS_DIFFER]);

    ($this->record)('TRANSFER_IN', [$t2], 7, $this->riyadh, $this->day->addDay());
    expect(TransferMatch::for($t1)['problem'])->toBeNull()
        ->and(TransferMatch::unmatchedCount($this->jeddah->id, $this->day))->toBe(0);

    // A third transfer on its own, not yet received: one row, its own.
    ($this->record)('TRANSFER_OUT', [$t3], 3);
    $rows = Livewire::actingAs($this->user)->test(ReportPage::class, ['report' => 'tracker-transfers'])->set('filters', ['warehouse' => 'all'])->viewData('rows')->items();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['cells']['reference']['text'])->toBe('TRF-ACME-2026-000703')
        ->and(TransferMatch::unmatchedCount($this->jeddah->id, $this->day))->toBe(1);
});

it('shows a group of transfers on one row of the report', function () {
    [$t1, $t2] = [($this->document)('TRANSFER', $this->riyadh), ($this->document)('TRANSFER', $this->riyadh)];
    ($this->record)('TRANSFER_OUT', [$t1, $t2], 9);

    $rows = Livewire::actingAs($this->user)->test(ReportPage::class, ['report' => 'tracker-transfers'])->set('filters', ['warehouse' => 'all'])->viewData('rows')->items();

    expect($rows)->toHaveCount(1)
        ->and(array_map(fn ($cell) => is_array($cell) ? $cell['text'] : $cell, $rows[0]['cells']))->toMatchArray([
            'reference' => 'TRF-ACME-2026-000701, TRF-ACME-2026-000702', 'from' => $this->jeddah->name, 'to' => 'Riyadh', 'out' => '9', 'in' => '',
        ]);
});

it('ticks several operations in the form and saves their total', function () {
    $notes = [($this->document)('OUT'), ($this->document)('OUT')];

    Livewire::actingAs($this->user)->test(MovementForm::class)
        ->set('customerId', $this->stock->customer->id)->set('warehouseId', $this->jeddah->id)->set('storageStatus', 'FROZEN')
        ->set('date', $this->day->toDateString())->set('direction', 'OUT')
        ->set('transactionIds', $notes)
        ->assertSee(__('tracker.form.picked', ['count' => 2]))
        ->set('pallets', '8')
        ->assertViewHas('valid', true)
        ->call('save')->assertHasNoErrors()->assertRedirect();

    expect(PalletMovement::where('movement_type', 'DELIVERY')->sole()->transactionIds())->toBe($notes);
});

it('keeps only operations that still fit when the header changes, and refuses mixed destinations', function () {
    $dammam = Warehouse::factory()->create(['name' => 'Dammam']);
    $note = ($this->document)('OUT');
    [$toRiyadh, $toDammam] = [($this->document)('TRANSFER', $this->riyadh), ($this->document)('TRANSFER', $dammam)];

    $form = Livewire::actingAs($this->user)->test(MovementForm::class)
        ->set('customerId', $this->stock->customer->id)->set('warehouseId', $this->jeddah->id)->set('storageStatus', 'FROZEN')
        ->set('date', $this->day->toDateString())->set('direction', 'OUT')
        ->set('transactionIds', [$note])
        ->set('type', 'TRANSFER_OUT')
        ->assertSet('transactionIds', [])
        ->set('transactionIds', [$toRiyadh, $toDammam])->set('pallets', '2')
        ->assertSee(__('tracker.errors.transfers_one_destination'))
        ->assertViewHas('valid', false);

    $form->set('transactionIds', [$toRiyadh])->assertViewHas('valid', true);
});

it('edits a movement with several operations', function () {
    $notes = [($this->document)('OUT'), ($this->document)('OUT')];
    $movement = ($this->record)('DELIVERY', $notes, 6);

    Livewire::actingAs($this->user)->test(MovementForm::class, ['movement' => $movement->id])
        ->assertSet('transactionIds', $notes)
        ->set('transactionIds', [$notes[1]])
        ->call('save')->assertHasNoErrors();

    expect($movement->transactionIds())->toBe([$notes[1]]);
});
