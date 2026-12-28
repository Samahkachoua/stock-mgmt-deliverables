<?php

use App\Livewire\Reports\ReportPage;
use App\Models\Customer;
use App\Models\User;
use App\Models\Warehouse;
use App\Reports\Reports;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Support\CompanyTime;
use App\Support\Format;
use App\Support\Pallets\PalletScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Exports;
use Tests\Support\Stock;

/*
 * The daily tracker's reports: Daily sheet (a month day by day), Monthly
 * summary (opening, totals, closing, peak, average) and Unmatched transfers.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    $this->jeddah = $this->stock->warehouse;
    $this->riyadh = Warehouse::factory()->create(['name' => 'Riyadh']);
    $this->stock->user->warehouses()->attach($this->riyadh);
    $this->admin = $this->stock->user->fresh();
    $this->acme = $this->stock->customer;
    // Last month: a whole month, so its figures don't depend on today.
    $this->month = CompanyTime::today()->startOfMonth()->subMonth();
    $this->scope = fn (?Warehouse $warehouse = null, string $status = 'FROZEN') => new PalletScope(($warehouse ?? $this->jeddah)->id, $this->acme->id, $status);
    $this->open = fn (int $pallets, ?CarbonImmutable $date = null, ?PalletScope $scope = null) => app(PalletLedgerService::class)
        ->setOpening($scope ?? ($this->scope)(), $date ?? $this->month, (string) $pallets, $this->admin);

    $number = 0;
    $this->document = function (string $type, ?Warehouse $from = null, ?Warehouse $to = null) use (&$number) {
        return (string) DB::table('stock_transaction')->insertGetId([
            'doc_no' => sprintf('%s-ACME-2026-%06d', ['IN' => 'REC', 'OUT' => 'DN', 'TRANSFER' => 'TRF'][$type], 900 + ++$number),
            'transaction_type' => $type, 'status' => 'POSTED', 'warehouse_id' => ($from ?? $this->jeddah)->id, 'to_warehouse_id' => $to?->id,
            'customer_id' => $this->acme->id, 'document_date' => CompanyTime::today()->toDateString(), 'created_by' => $this->admin->id,
        ], 'id');
    };
    $this->move = fn (string $type, int $pallets, CarbonImmutable $date, array $extra = []) => app(PalletLedgerService::class)->record(new PalletMovementInput(...$extra + [
        'customerId' => $this->acme->id, 'warehouseId' => $this->jeddah->id, 'storageStatus' => 'FROZEN', 'date' => $date, 'type' => $type,
        'transactionId' => $extra['transactionId'] ?? ($this->document)($type === 'DELIVERY' ? 'OUT' : 'IN'), 'pallets' => (string) $pallets,
    ]), $this->admin);

    $this->page = fn (string $report, array $filters = [], ?User $user = null) => Livewire::actingAs($user ?? $this->admin)
        ->test(ReportPage::class, ['report' => $report])->set('filters', $filters);
    /** Rows as column => shown text. */
    $this->rows = fn ($page) => array_map(
        fn (array $row) => array_map(fn ($cell) => is_array($cell) ? $cell['text'] : $cell, $row['cells']),
        $page->viewData('rows')->items(),
    );
    $this->sheet = fn (array $extra = []) => $extra + ['customer' => $this->acme->id, 'warehouse' => $this->jeddah->id, 'storage' => 'FROZEN', 'month' => $this->month->format('Y-m')];
});

describe('daily sheet', function () {
    it('has a row for every day of the month, with the balance carried over quiet days', function () {
        ($this->open)(10, $this->month->subMonth());
        ($this->move)('RECEIPT', 6, $this->month->addDays(4), ['looseBoxes' => '30', 'cbm' => '4.5', 'palletsWrapped' => '6', 'overtime' => '2']);
        ($this->move)('DELIVERY', 9, $this->month->addDays(4));
        ($this->move)('DELIVERY', 2, $this->month->addDays(9), ['looseBoxes' => '5']);
        app(PalletLedgerService::class)->adjust(($this->scope)(), $this->month->addDays(11), '4', 'OTHER', null, $this->admin);

        $page = ($this->page)('daily-tracker', ($this->sheet)());
        $rows = ($this->rows)($page);

        expect($rows)->toHaveCount($this->month->daysInMonth)
            ->and(array_column($rows, 'day')[0])->toBe(Format::date($this->month))
            // Day 1: nothing happened, the previous month's balance.
            ->and([$rows[0]['opening'], $rows[0]['pallets_in'], $rows[0]['closing'], $rows[0]['movements']])->toBe(['10', '', '10', ''])
            // Day 5: in and out the same day.
            ->and([$rows[4]['opening'], $rows[4]['pallets_in'], $rows[4]['pallets_out'], $rows[4]['closing']])->toBe(['10', '6', '9', '7'])
            ->and([$rows[4]['boxes_in'], $rows[4]['cbm_in'], $rows[4]['wrapped'], $rows[4]['overtime']])->toBe(['30', '4.5', '6', '2'])
            ->and($rows[4]['movements'])->toBe("REC-ACME-2026-000901\nDN-ACME-2026-000902")
            ->and([$rows[5]['opening'], $rows[5]['closing']])->toBe(['7', '7'])
            ->and([$rows[9]['pallets_out'], $rows[9]['boxes_out'], $rows[9]['closing']])->toBe(['2', '5', '5'])
            ->and([$rows[11]['adjusted'], $rows[11]['closing'], $rows[11]['movements']])->toBe(['-1', '4', __('tracker.types.ADJUSTMENT_OUT')])
            ->and(end($rows)['closing'])->toBe('4');

        $total = array_map(fn ($cell) => $cell['text'], $page->viewData('footer')[0]['cells']);
        expect([$total['opening'], $total['pallets_in'], $total['pallets_out'], $total['adjusted'], $total['closing'], $total['boxes_in'], $total['boxes_out']])
            ->toBe(['10', '6', '11', '-1', '4', '30', '5'])
            ->and(array_column($page->viewData('summary'), 'value'))->toHaveCount(4);

        // Each movement is a link to its page.
        $page->assertSeeHtml('REC-ACME-2026-000901</bdi></a>');
    });

    it('shows a delivery note by its order number', function () {
        ($this->open)(10);
        $this->stock->post('IN', [$this->stock->line('BEANS', 960)]);
        $note = $this->stock->deliver([$this->stock->line('BEANS', 12)]);
        $order = (string) DB::table('stock_draft')->where('id', $note->draft_id)->value('doc_no');
        ($this->move)('DELIVERY', 3, $this->month->addDays(4), ['transactionId' => $note->id]);
        ($this->move)('RECEIPT', 2, $this->month->addDays(4));

        $rows = ($this->rows)(($this->page)('daily-tracker', ($this->sheet)()));

        expect($order)->toStartWith('ORD-')
            ->and($rows[4]['movements'])->toBe($order."\nREC-ACME-2026-000901")
            ->and($rows[4]['movements'])->not->toContain((string) $note->doc_no);
    });

    it('stops at today, and shows the opening as opening, not as pallets in', function () {
        ($this->open)(25, CompanyTime::today()->startOfMonth());
        $page = ($this->page)('daily-tracker', ($this->sheet)(['month' => CompanyTime::today()->format('Y-m')]));
        $rows = ($this->rows)($page);

        expect($rows)->toHaveCount(CompanyTime::today()->day)
            ->and([$rows[0]['opening'], $rows[0]['pallets_in'], $rows[0]['closing'], $rows[0]['movements']])->toBe(['25', '', '25', __('tracker.types.OPENING')])
            ->and($page->viewData('footer')[0]['cells']['pallets_in']['text'])->toBe('0');
    });

    it('asks for what it needs, and says when no opening is set', function () {
        expect(($this->page)('daily-tracker')->viewData('missing'))->toBe(__('reports.daily_tracker.choose'))
            ->and(($this->page)('daily-tracker', ($this->sheet)())->viewData('missing'))->toBe(__('reports.daily_tracker.no_opening'));
    });

    it('exports every day, quiet ones with 0', function () {
        ($this->open)(10);
        ($this->move)('RECEIPT', 1200, $this->month->addDays(1));
        $file = Exports::fromDownload(($this->page)('daily-tracker', ($this->sheet)())->call('export', 'xlsx'));
        [$header, $rows] = Exports::xlsxContent($file['content']);
        $keys = array_flip(array_keys(Reports::get('daily-tracker')->columns()));

        // The days and the Total row.
        expect($header)->toHaveCount(count($keys))
            ->and($rows)->toHaveCount($this->month->daysInMonth + 1)
            ->and([$rows[0][$keys['closing']], $rows[1][$keys['pallets_in']], $rows[1][$keys['closing']], $rows[2][$keys['pallets_in']]])->toEqual([10, 1200, 1210, 0]);
    });
});

describe('monthly summary', function () {
    it('gives opening, in, out, closing, peak and average per month', function () {
        ($this->open)(10, $this->month->subMonth()->addDays(9));
        // +20 and -15 on one day: that day closes at 15, never 30.
        ($this->move)('RECEIPT', 20, $this->month);
        ($this->move)('DELIVERY', 15, $this->month);
        ($this->move)('DELIVERY', 5, $this->month->addDays(10), ['handledPallets' => '3']);

        $rows = ($this->rows)(($this->page)('tracker-monthly', ['month' => 'all', 'warehouse' => 'all']));
        $days = $this->month->daysInMonth;
        [$current, $last, $first] = $rows;

        expect($rows)->toHaveCount(3)
            ->and($last['month'])->toBe(Format::month($this->month))
            ->and([$last['opening'], $last['pallets_in'], $last['pallets_out'], $last['closing'], $last['peak'], $last['handled']])->toBe(['10', '20', '20', '10', '15', '3'])
            ->and($last['average'])->toBe(Format::qty(round((15 * 10 + 10 * ($days - 10)) / $days, 1)))
            // The month of the opening: its pallets are the opening, not "in".
            ->and([$first['opening'], $first['pallets_in'], $first['closing'], $first['peak']])->toBe(['10', '0', '10', '10'])
            ->and([$current['opening'], $current['closing'], $current['average']])->toBe(['10', '10', '10']);
    });

    it('agrees with a day-by-day calculation', function () {
        mt_srand(7);
        $balance = 40;
        ($this->open)(40);
        $expected = [];

        for ($day = $this->month; $day->lt($this->month->endOfMonth()); $day = $day->addDay()) {
            if (mt_rand(0, 2) > 0) {
                $in = mt_rand(1, 12);
                ($this->move)('RECEIPT', $in, $day);
                $balance += $in;
            }
            if (mt_rand(0, 2) > 0) {
                $out = mt_rand(1, min(15, $balance));
                ($this->move)('DELIVERY', $out, $day);
                $balance -= $out;
            }
            $expected[] = $balance;
        }

        $page = ($this->page)('tracker-monthly', ['month' => $this->month->format('Y-m'), 'warehouse' => $this->jeddah->id]);
        $row = ($this->rows)($page)[0];
        $daily = ($this->rows)(($this->page)('daily-tracker', ($this->sheet)()));

        expect([$row['closing'], $row['peak'], $row['average']])->toBe([
            (string) $balance, (string) max($expected), Format::qty(round(array_sum($expected) / count($expected), 1)),
        ])->and(array_map(intval(...), array_column($daily, 'closing')))->toBe($expected);
    });

    it('opens a month\'s daily sheet from its row', function () {
        $opening = ($this->open)(10);
        $page = ($this->page)('tracker-monthly', ['month' => $this->month->format('Y-m'), 'warehouse' => 'all']);
        $link = $page->viewData('rows')->items()[0]['link'];

        expect($link)->toBe(route('reports.daily-tracker.month', [$opening->id, $this->month->format('Y-m')]));
        $this->actingAs($this->admin)->get($link)->assertRedirect(route('reports.show', 'daily-tracker'));
        Livewire::actingAs($this->admin)->test(ReportPage::class, ['report' => 'daily-tracker'])->assertSet('filters', ($this->sheet)());
    });

    it('adds up the totals of every page, not the balances', function () {
        ($this->open)(10);
        ($this->open)(3, null, ($this->scope)($this->riyadh));
        ($this->move)('RECEIPT', 4, $this->month->addDays(2));
        ($this->move)('RECEIPT', 5, $this->month->addDays(2), ['warehouseId' => $this->riyadh->id, 'transactionId' => ($this->document)('IN', $this->riyadh)]);

        $cells = ($this->page)('tracker-monthly', ['month' => 'all', 'warehouse' => 'all'])->viewData('footer')[0]['cells'];
        expect($cells['pallets_in']['text'])->toBe('9')->and($cells)->not->toHaveKeys(['opening', 'closing', 'peak', 'average']);
    });
});

describe('unmatched transfers', function () {
    beforeEach(function () {
        ($this->open)(50);
        ($this->open)(50, null, ($this->scope)($this->riyadh));
        $this->transfer = function (?int $out, ?int $in, int $day = 3) {
            $id = ($this->document)('TRANSFER', $this->jeddah, $this->riyadh);
            $out === null ?: ($this->move)('TRANSFER_OUT', $out, $this->month->addDays($day), ['transactionId' => $id]);
            $in === null ?: ($this->move)('TRANSFER_IN', $in, $this->month->addDays($day + 1), ['transactionId' => $id, 'warehouseId' => $this->riyadh->id]);
        };
    });

    it('lists what is missing or differs, and nothing that matches', function () {
        ($this->transfer)(5, 5);
        ($this->transfer)(6, null, 8);
        ($this->transfer)(null, 2, 9);
        ($this->transfer)(8, 7, 2);
        $rows = fn (array $filters = []) => array_map(fn (array $row) => [$row['out'], $row['in'], $row['difference'], $row['problem']], ($this->rows)(($this->page)('tracker-transfers', $filters + ['warehouse' => 'all'])));

        expect($rows())->toBe([
            ['8', '7', '-1', __('reports.tracker_transfers.pallets_differ')],
            ['6', '', '-6', __('reports.tracker_transfers.in_missing')],
            ['', '2', '+2', __('reports.tracker_transfers.out_missing')],
        ])
            ->and($rows(['problem' => 'in_missing']))->toHaveCount(1)
            ->and($rows(['problem' => 'pallets_differ']))->toHaveCount(1)
            ->and($rows(['from' => $this->month->addDays(8)->toDateString()]))->toHaveCount(2)
            ->and($rows(['search' => 'TRF-ACME-2026-000904']))->toHaveCount(1)
            ->and($rows(['customer' => Customer::factory()->create()->id]))->toBe([]);
    });

    it('shows a transfer out to the warehouse that still has to record it', function () {
        ($this->transfer)(6, null);

        expect(($this->rows)(($this->page)('tracker-transfers', [], userWithRole('MANAGER', $this->riyadh))))->toHaveCount(1)
            ->and(($this->rows)(($this->page)('tracker-transfers', [], userWithRole('MANAGER', Warehouse::factory()->create()))))->toBe([]);
    });
});

it('shows only the user\'s warehouses and, to a customer user, only their own pallets', function () {
    ($this->open)(10);
    ($this->open)(3, null, ($this->scope)($this->riyadh));
    $other = Customer::factory()->create();
    ($this->open)(7, null, new PalletScope($this->riyadh->id, $other->id, 'FROZEN'));
    $openings = fn (User $user) => collect(($this->rows)(($this->page)('tracker-monthly', ['month' => $this->month->format('Y-m'), 'warehouse' => 'all'], $user)))->pluck('opening')->sort()->values()->all();

    $portal = userWithPermissions($this->riyadh, ['report.tracker_monthly.view']);
    User::whereKey($portal->id)->update(['customer_id' => $this->acme->id]);

    expect($openings($this->admin))->toBe(['3', '7', '10'])
        ->and($openings(userWithRole('MANAGER', $this->riyadh)))->toBe(['3', '7'])
        ->and($openings($portal->fresh()))->toBe(['3']);
    // Without the Daily sheet's permission a row opens nothing.
    expect(($this->page)('tracker-monthly', ['month' => 'all', 'warehouse' => 'all'], $portal->fresh())->viewData('rows')->items()[0]['link'])->toBeNull();
    $this->actingAs(userWithRole('OPERATOR', $this->jeddah))->get(route('reports.show', 'daily-tracker'))->assertForbidden();
});

it('offers the months from the first movement to this one', function () {
    ($this->open)(10, $this->month->subMonth());
    $choices = ($this->page)('daily-tracker')->viewData('choices')['month'];

    expect(array_keys($choices))->toBe([CompanyTime::today()->format('Y-m'), $this->month->format('Y-m'), $this->month->subMonth()->format('Y-m')])
        ->and(($this->page)('daily-tracker', ['month' => '1999-01'])->get('filters')['month'])->toBe(CompanyTime::today()->format('Y-m'));
});

it('is translated', function (string $locale) {
    $this->admin->update(['preferred_lang' => $locale]);
    ($this->open)(10);

    foreach (['daily-tracker', 'tracker-monthly', 'tracker-transfers'] as $report) {
        $this->actingAs($this->admin)->get(route('reports.show', $report))->assertOk()->assertDontSee('reports.daily_tracker')->assertDontSee('reports.tracker_')->assertDontSee('tracker.balance')->assertDontSee('tracker.fields');
    }
})->with(['en', 'ar', 'fr']);
