<?php

use App\Livewire\Pallets\AdjustmentForm;
use App\Livewire\Pallets\MonthClose;
use App\Livewire\Pallets\MovementPage;
use App\Livewire\Pallets\OpeningList;
use App\Models\PalletMovement;
use App\Models\Warehouse;
use App\Services\Pallets\Exceptions\PalletMonthClosed;
use App\Services\Pallets\Exceptions\PalletMonthCloseRefused;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Support\CompanyTime;
use App\Support\Format;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMonths;
use App\Support\Pallets\PalletMovements;
use App\Support\Pallets\PalletScope;
use App\Support\Pallets\TransferMatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Stock;

/*
 * The daily tracker's Pallet adjustment form, Opening pallets list and Month
 * close page, and the rule that a closed month locks every month before it.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    $this->user = $this->stock->user;
    startIn($this->user, $this->stock->warehouse);
    $this->service = app(PalletLedgerService::class);
    $this->scope = new PalletScope($this->stock->warehouse->id, $this->stock->customer->id, 'FROZEN');
    // Three months back to this one.
    $this->month = fn (int $ago) => CompanyTime::today()->startOfMonth()->subMonths($ago);
    $this->open = fn (int $pallets, CarbonImmutable $date, string $status = 'FROZEN') => $this->service->setOpening(
        new PalletScope($this->scope->warehouseId, $this->scope->customerId, $status), $date, (string) $pallets, $this->user,
    );
    $this->move = function (string $type, int $pallets, CarbonImmutable $date, ?Warehouse $to = null) {
        $transfer = str_starts_with($type, 'TRANSFER');
        $document = (string) DB::table('stock_transaction')->insertGetId([
            'doc_no' => 'TST-'.Str::upper(Str::random(10)), 'transaction_type' => $transfer ? 'TRANSFER' : ($type === 'DELIVERY' ? 'OUT' : 'IN'),
            'status' => 'POSTED', 'warehouse_id' => $this->scope->warehouseId, 'to_warehouse_id' => $to?->id,
            'customer_id' => $this->scope->customerId, 'document_date' => $date->toDateString(), 'created_by' => $this->user->id,
        ], 'id');

        return $this->service->record(new PalletMovementInput(
            customerId: $this->scope->customerId, warehouseId: $this->scope->warehouseId, storageStatus: 'FROZEN',
            date: $date, type: $type, transactionId: $document, pallets: (string) $pallets,
        ), $this->user);
    };
    $this->adjustment = fn () => Livewire::actingAs($this->user)->test(AdjustmentForm::class)
        ->set('customerId', $this->scope->customerId)->set('storageStatus', 'FROZEN');
    $this->monthPage = fn () => Livewire::actingAs($this->user)->test(MonthClose::class);
});

describe('adjustment', function () {
    it('shows the balance and the difference, asks, then saves the count', function () {
        ($this->open)(10, ($this->month)(1));

        $form = ($this->adjustment)()
            ->assertSeeHtml('data-system>10<')
            ->assertViewHas('valid', false)
            ->set('counted', '7')->assertViewHas('difference', -3)->assertSee('-3')
            ->set('reason', 'LOSS_THEFT')->set('remarks', 'Counted twice')
            ->assertViewHas('valid', true)
            ->call('save')
            ->assertSee(__('tracker.adjustment.confirm_title', ['pallets' => '-3']));

        expect(PalletMovement::count())->toBe(1);
        $form->call('runConfirmed')->assertHasNoErrors()->assertRedirect();

        $saved = PalletMovement::where('movement_type', 'ADJUSTMENT_OUT')->sole();
        expect([$saved->counted_pallets, $saved->system_pallets, $saved->reason_code])->toBe([7, 10, 'LOSS_THEFT'])
            ->and(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(7);
        Livewire::actingAs($this->user)->test(MovementPage::class, ['movement' => $saved->id])
            ->assertSee(__('tracker.reasons.LOSS_THEFT'))->assertViewHas('canEdit', false)->assertViewHas('canDelete', true);
    });

    it('takes 0 as a count', function () {
        ($this->open)(4, ($this->month)(1));

        ($this->adjustment)()->set('counted', '0')->set('reason', 'OTHER')->call('save')->call('runConfirmed')->assertHasNoErrors();
        expect(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(0);
    });

    it('says at once when the count can\'t be saved', function () {
        $day = ($this->month)(1)->addDays(4);
        ($this->open)(10, ($this->month)(1));
        ($this->move)('DELIVERY', 8, $day->addDays(5));

        ($this->adjustment)()->set('date', $day->toDateString())
            ->set('counted', '10')->assertSee(__('tracker.errors.no_difference', ['count' => '10']))
            ->set('counted', '5')->assertSee(__('tracker.errors.count_too_low'))->assertViewHas('valid', false)
            ->set('counted', '2.5')->assertSee(__('tracker.errors.whole_number', ['max' => '999,999']))
            ->set('counted', '8')->set('reason', 'OTHER')->assertViewHas('valid', true)
            ->set('date', CompanyTime::today()->addDay()->toDateString())->assertSee(__('tracker.errors.future_date'))->assertViewHas('system', null);
    });

    it('needs the opening first', function () {
        ($this->adjustment)()->assertSeeHtml('data-opening-missing')->set('counted', '5')->set('reason', 'OTHER')
            ->assertViewHas('valid', false)->call('save')->assertHasErrors('storageStatus');
    });

    it('checks again when the balance changed after the question', function () {
        ($this->open)(10, ($this->month)(1));
        $form = ($this->adjustment)()->set('counted', '12')->set('reason', 'OTHER')->call('save');

        ($this->move)('RECEIPT', 2, CompanyTime::today());
        $form->call('runConfirmed')->assertHasErrors('counted')->assertNoRedirect();
        expect(PalletMovement::where('movement_type', 'ADJUSTMENT_IN')->exists())->toBeFalse();
    });
});

it('lists the openings only', function () {
    ($this->open)(10, ($this->month)(1));
    ($this->open)(3, ($this->month)(0), 'AMBIENT');
    ($this->move)('RECEIPT', 5, CompanyTime::today());
    $list = Livewire::actingAs($this->user)->test(OpeningList::class);
    $pallets = fn () => array_column($list->viewData('rows')->items(), 'pallets');

    expect($pallets())->toBe(['+3', '+10']);
    $list->set('storage', 'FROZEN');
    expect($pallets())->toBe(['+10']);
    $list->set('storage', '')->set('search', 'acme');
    expect($pallets())->toHaveCount(2);
    $list->set('type', 'RECEIPT');
    expect($pallets())->toHaveCount(2);
});

describe('month close', function () {
    it('offers Close on the oldest open month only, and Reopen on the latest closed one', function () {
        ($this->open)(10, ($this->month)(3));
        $states = fn () => array_map(fn (array $row) => $row['state'].($row['closable'] ? ' close' : '').($row['reopenable'] ? ' reopen' : ''), PalletMonths::of($this->scope->warehouseId));

        expect($states())->toBe(['running', 'open', 'open', 'open close']);

        $page = ($this->monthPage)();
        $page->call('askClose', ($this->month)(2)->toDateString())->assertNotFound();
        $page = ($this->monthPage)()->call('askClose', ($this->month)(3)->toDateString())
            ->assertSee(__('tracker.months.close_title', ['month' => Format::month(($this->month)(3)), 'warehouse' => 'Beirut Main']))
            ->call('runConfirmed')
            ->assertSee($this->user->full_name);
        expect($states())->toBe(['running', 'open', 'open close', 'closed reopen']);

        $page->call('askClose', ($this->month)(2)->toDateString())->call('runConfirmed');
        expect($states())->toBe(['running', 'open close', 'closed reopen', 'closed']);

        $page->call('askReopen', ($this->month)(2)->toDateString())
            ->call('runConfirmed')->assertHasErrors('confirmReason')
            ->set('confirmReason', 'Late receipt')->call('runConfirmed')->assertHasNoErrors()
            ->assertSee('Late receipt');
        expect($states())->toBe(['running', 'open', 'open close', 'closed reopen']);
    });

    it('says how many transfers of the month don\'t match, without blocking', function () {
        $riyadh = Warehouse::factory()->create();
        $this->user->warehouses()->attach($riyadh);
        $user = $this->user->fresh();
        $there = new PalletScope($riyadh->id, $this->scope->customerId, 'FROZEN');
        ($this->open)(10, ($this->month)(1));
        $this->service->setOpening($there, ($this->month)(1), '0', $user);
        $out = ($this->move)('TRANSFER_OUT', 4, ($this->month)(1)->addDays(2), $riyadh);
        ($this->move)('RECEIPT', 1, ($this->month)(1)->addDays(2));
        $month = ($this->month)(1);

        expect(TransferMatch::unmatchedCount($this->scope->warehouseId, $month))->toBe(1)
            ->and(TransferMatch::unmatchedCount($this->scope->warehouseId, ($this->month)(0)))->toBe(0);
        ($this->monthPage)()->call('askClose', $month->toDateString())->assertSee(trans_choice('tracker.months.unmatched', 1));

        $this->service->record(new PalletMovementInput($there->customerId, $riyadh->id, 'FROZEN', $month->addDays(3), 'TRANSFER_IN', $out->transactionIds()[0], '4'), $user);
        expect(TransferMatch::unmatchedCount($this->scope->warehouseId, $month))->toBe(0);
    });

    it('lets a manager close but only an administrator reopen', function () {
        ($this->open)(10, ($this->month)(1));
        $this->user = userWithRole('MANAGER', $this->stock->warehouse);
        $month = ($this->month)(1)->toDateString();

        ($this->monthPage)()->call('askClose', $month)->call('runConfirmed')
            ->assertDontSee(__('tracker.months.reopen'))
            ->call('askReopen', $month)->assertForbidden();
        expect($this->service->isClosed($this->scope->warehouseId, ($this->month)(1)))->toBeTrue();
    });

    it('locks the months before a closed one, even those never closed', function () {
        // Another customer has nothing before the closed month: its opening there would change closed figures.
        ($this->open)(10, ($this->month)(1));
        $this->service->closeMonth($this->scope->warehouseId, ($this->month)(1), $this->user);
        $before = ($this->month)(2)->addDays(9);

        expect($this->service->isClosed($this->scope->warehouseId, $before))->toBeTrue()
            ->and(fn () => ($this->open)(5, $before, 'AMBIENT'))->toThrow(PalletMonthClosed::class)
            ->and(fn () => $this->service->closeMonth($this->scope->warehouseId, ($this->month)(2), $this->user))->toThrow(PalletMonthCloseRefused::class)
            ->and(fn () => DB::transaction(fn () => DB::table('pallet_movement')->insert([
                'warehouse_id' => $this->scope->warehouseId, 'customer_id' => $this->scope->customerId, 'storage_status' => 'AMBIENT',
                'movement_date' => $before->toDateString(), 'movement_type' => 'OPENING', 'pallets' => 5, 'created_by' => $this->user->id,
            ])))->toThrow(QueryException::class, 'Pallet month closed');

        ($this->open)(5, ($this->month)(0), 'AMBIENT');
    });
});

it('opens each page only with its permission and marks its own sidebar entry', function () {
    ($this->open)(10, ($this->month)(1));
    $pages = ['openings', 'opening', 'adjustment', 'month-close'];
    $status = fn (string $role) => array_map(fn (string $page) => $this->actingAs(userWithRole($role, $this->stock->warehouse))->get(PalletMovements::route($page))->status(), $pages);

    expect($status('ADMIN'))->toBe([200, 200, 200, 200])
        ->and($status('MANAGER'))->toBe([200, 200, 200, 200])
        ->and($status('DATA_ENTRY'))->toBe([403, 403, 403, 403])
        ->and($status('AUDITOR'))->toBe([403, 403, 403, 403]);

    foreach (['' => '', 'openings' => 'openings', 'opening' => 'openings', 'adjustment' => 'adjustment', 'month-close' => 'month-close'] as $page => $entry) {
        $html = $this->actingAs($this->user)->get(PalletMovements::route($page))->getContent();
        preg_match_all('/href="([^"]+)"[^>]*?aria-current="page"/s', $html, $marked);
        expect(array_values(array_unique($marked[1])))->toBe([PalletMovements::route($entry)]);
    }
});

it('says everything in each language', function (string $locale) {
    $this->user->update(['preferred_lang' => $locale]);
    ($this->open)(10, ($this->month)(1));

    foreach (['openings', 'adjustment', 'month-close'] as $page) {
        $this->actingAs($this->user)->get(PalletMovements::route($page))->assertOk()->assertDontSee('tracker.');
    }
})->with(['en', 'ar', 'fr']);
