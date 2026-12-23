<?php

use App\Models\Customer;
use App\Models\Warehouse;
use App\Services\Pallets\PalletLedgerService;
use App\Support\CompanyTime;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * Two separate processes, each with its own database connection, record a
 * delivery of the same last 10 pallets in the daily tracker at the same
 * moment (each with its own Delivery note). Exactly one may: the scope's lock
 * makes the second see the first, and it is refused as not enough pallets.
 *
 * This test commits real rows, so it can't run inside RefreshDatabase's
 * transaction (tests/Pest.php gives this folder no database trait). It cleans
 * up everything it created.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--force' => true]);

    $this->warehouse = Warehouse::factory()->create();
    $this->customer = Customer::factory()->create();
    $this->user = userWithRole('MANAGER', $this->warehouse);
    $this->scope = new PalletScope($this->warehouse->id, $this->customer->id, 'FROZEN');

    app(PalletLedgerService::class)->setOpening($this->scope, CompanyTime::today(), '10', $this->user);

    $this->notes = collect([1, 2])->map(fn () => (string) DB::table('stock_transaction')->insertGetId([
        'doc_no' => 'RACE-'.Str::upper(Str::random(10)),
        'transaction_type' => 'OUT',
        'status' => 'DISPATCHED',
        'warehouse_id' => $this->warehouse->id,
        'customer_id' => $this->customer->id,
        'document_date' => CompanyTime::today()->toDateString(),
        'created_by' => $this->user->id,
    ], 'id'))->all();
});

afterEach(function () {
    $movements = DB::table('pallet_movement')->where('customer_id', $this->customer->id)->pluck('id');

    DB::table('audit_log')->where('entity', 'pallet_movement')->whereIn('entity_id', $movements)->delete();
    DB::table('pallet_day')->where('customer_id', $this->customer->id)->delete();
    DB::table('pallet_movement_operation')->whereIn('movement_id', $movements)->delete();
    DB::table('pallet_movement')->whereIn('id', $movements)->delete();
    DB::table('stock_transaction')->whereIn('id', $this->notes)->delete();
    DB::table('user_role')->where('user_id', $this->user->id)->delete();
    DB::table('user_warehouse')->where('user_id', $this->user->id)->delete();
    DB::table('app_user')->where('id', $this->user->id)->delete();
    DB::table('customer')->where('id', $this->customer->id)->delete();
    DB::table('warehouse')->where('id', $this->warehouse->id)->delete();
});

it('lets only one of two simultaneous deliveries take the last pallets', function () {
    $results = Race::run(__DIR__.'/pallet-worker.php', [
        'notes' => $this->notes,
        'customer' => $this->customer->id,
        'warehouse' => $this->warehouse->id,
        'user' => $this->user->id,
        'pallets' => 10,
    ]);

    $succeeded = array_values(array_filter($results, fn ($result) => $result['ok']));
    $refused = array_values(array_filter($results, fn ($result) => ! $result['ok']));

    expect($succeeded)->toHaveCount(1)
        ->and($refused)->toHaveCount(1)
        ->and($refused[0]['error'])->toBe('PalletBalanceNegative')
        ->and(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(0)
        ->and(DB::table('pallet_movement')->where('customer_id', $this->customer->id)->where('movement_type', 'DELIVERY')->count())->toBe(1);
});
