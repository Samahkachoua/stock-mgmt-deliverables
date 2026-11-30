<?php

use App\Support\Search\GlobalSearch;
use App\Support\Transactions\TransactionTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Stock;

/*
 * `operations:renumber`: gives operations numbered before per-customer
 * numbers (REC-2026-000041) their per-customer number (REC-ACME-2026-000001),
 * keeping the old one for links and searches.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    $this->year = CarbonImmutable::now('Asia/Beirut')->year;

    $this->first = $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);
    $this->second = $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);
    $this->order = $this->stock->order([$this->stock->line('BEANS', 2)]);

    // As they were numbered before: one series per type for every customer.
    DB::table('stock_transaction')->where('id', $this->first->id)->update(['doc_no' => "REC-{$this->year}-000041"]);
    DB::table('stock_transaction')->where('id', $this->second->id)->update(['doc_no' => "REC-{$this->year}-000042"]);
    DB::table('stock_draft')->where('id', $this->order->id)->update(['doc_no' => "DRI-{$this->year}-000007"]);
    DB::table('doc_counter')->delete();

    DB::table('notification')->insert([
        'user_id' => $this->stock->user->id, 'kind' => 'INFO', 'event' => 'approval.approved',
        'entity' => 'stock_transaction', 'entity_id' => $this->second->id,
        'params' => json_encode(['reference' => "REC-{$this->year}-000042"]),
    ]);
    $this->job = DB::table('import_job')->insertGetId([
        'job_type' => 'OPENING_BALANCE', 'file_name' => 'stock.xlsx', 'status' => 'CONFIRMED', 'created_by' => $this->stock->user->id,
        'result' => json_encode(['documents' => ["REC-{$this->year}-000041"], 'lines' => 1]),
    ], 'id');
});

it('changes nothing without --apply', function () {
    $this->artisan('operations:renumber')
        ->expectsOutputToContain("REC-{$this->year}-000041 → REC-ACME-{$this->year}-000001")
        ->assertSuccessful();

    expect(DB::table('stock_transaction')->where('id', $this->first->id)->value('doc_no'))->toBe("REC-{$this->year}-000041")
        ->and(DB::table('doc_counter')->count())->toBe(0);
});

it('renumbers per customer in creation order and keeps the old number', function () {
    $this->artisan('operations:renumber', ['--apply' => true])->assertSuccessful();

    $y = $this->year;
    $first = DB::table('stock_transaction')->where('id', $this->first->id)->first();
    $order = DB::table('stock_draft')->where('id', $this->order->id)->first();

    expect([$first->doc_no, $first->old_doc_no])->toBe(["REC-ACME-$y-000001", "REC-$y-000041"])
        ->and(DB::table('stock_transaction')->where('id', $this->second->id)->value('doc_no'))->toBe("REC-ACME-$y-000002")
        // The old DRI- prefix becomes today's ORD-.
        ->and([$order->doc_no, $order->old_doc_no])->toBe(["ORD-ACME-$y-000001", "DRI-$y-000007"])
        ->and(json_decode(DB::table('notification')->value('params'), true)['reference'])->toBe("REC-ACME-$y-000002")
        ->and(json_decode(DB::table('import_job')->where('id', $this->job)->value('result'), true)['documents'])->toBe(["REC-ACME-$y-000001"]);

    // New saves continue each series.
    expect($this->stock->post('IN', [$this->stock->line('BEANS', 1)])->doc_no)->toBe("REC-ACME-$y-000003")
        ->and($this->stock->order([$this->stock->line('BEANS', 1)])->doc_no)->toBe("ORD-ACME-$y-000002");

    // A second run finds nothing to change and keeps the first old number.
    $this->artisan('operations:renumber', ['--apply' => true])
        ->expectsOutputToContain('0 number(s) changed.')
        ->assertSuccessful();

    expect(DB::table('stock_transaction')->where('id', $this->first->id)->value('old_doc_no'))->toBe("REC-$y-000041");
});

it('sends old links on to the new number and finds documents by their old number', function () {
    $this->artisan('operations:renumber', ['--apply' => true])->assertSuccessful();

    $y = $this->year;
    $receive = TransactionTypes::get('IN');
    $this->actingAs($this->stock->user);

    $this->get($receive->route('show', "REC-$y-000041"))->assertRedirect($receive->route('show', "REC-ACME-$y-000001"));
    $this->get($receive->route('print', "REC-$y-000041"))->assertRedirect($receive->route('print', "REC-ACME-$y-000001"));
    $this->get(route('orders.show', "DRI-$y-000007"))->assertRedirect(route('orders.show', "ORD-ACME-$y-000001"));
    $this->get(route('orders.print', "DRI-$y-000007"))->assertRedirect(route('orders.print', "ORD-ACME-$y-000001"));
    $this->get($receive->route('show', "REC-$y-000999"))->assertNotFound();

    $this->get($receive->route('show', "REC-ACME-$y-000001"))->assertOk()
        ->assertSee(__('transactions.details.previous_no'))
        ->assertSee("REC-$y-000041");

    $found = GlobalSearch::run("REC-$y-000041");
    expect(json_encode($found))->toContain("REC-ACME-$y-000001");
});

it('stops when two customers would get the same code in numbers', function () {
    DB::table('customer')->insert(['code' => 'acme', 'name' => 'Acme Lowercase']);

    $this->artisan('operations:renumber', ['--apply' => true])
        ->expectsOutputToContain('ACME: Acme Foods, Acme Lowercase')
        ->assertFailed();

    expect(DB::table('stock_transaction')->where('id', $this->first->id)->value('doc_no'))->toBe("REC-{$this->year}-000041");
});
