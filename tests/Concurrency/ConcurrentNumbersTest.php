<?php

use App\Models\Customer;
use App\Models\Product;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Support\Race;

/*
 * Two separate processes save a Receipt for the same customer at the same
 * moment. Each must get its own number, one after the other, with no gap.
 *
 * Commits real rows (no RefreshDatabase in this folder) and cleans them up.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--force' => true]);

    $this->warehouse = Warehouse::factory()->create();
    $this->customer = Customer::factory()->create(['code' => 'RACE'.random_int(1000, 9999)]);
    $this->user = userWithRole('OPERATOR', $this->warehouse);
    $this->product = Product::create([
        'customer_id' => $this->customer->id, 'sku' => 'RACE-'.uniqid(), 'name_en' => 'Numbered item',
        'base_unit_id' => Unit::where('code', 'PC')->value('id'),
    ]);
    $this->product->units()->create(['unit_id' => $this->product->base_unit_id, 'factor_to_base' => 1, 'is_default' => true]);
});

afterEach(function () {
    $transactions = DB::table('stock_transaction')->where('customer_id', $this->customer->id)->pluck('id');
    $lines = DB::table('stock_transaction_line')->whereIn('transaction_id', $transactions)->pluck('id');

    DB::table('audit_log')->whereIn('entity_id', $transactions)->delete();
    DB::table('stock_movement')->whereIn('transaction_id', $transactions)->delete();
    DB::table('stock_transaction_line')->whereIn('id', $lines)->delete();
    DB::table('stock_transaction')->whereIn('id', $transactions)->delete();
    DB::table('stock_balance')->where('customer_id', $this->customer->id)->delete();
    DB::table('doc_counter')->where('customer_id', $this->customer->id)->delete();
    DB::table('product_unit')->where('product_id', $this->product->id)->delete();
    DB::table('product')->where('id', $this->product->id)->delete();
    DB::table('user_role')->where('user_id', $this->user->id)->delete();
    DB::table('user_warehouse')->where('user_id', $this->user->id)->delete();
    DB::table('app_user')->where('id', $this->user->id)->delete();
    DB::table('customer')->where('id', $this->customer->id)->delete();
    DB::table('warehouse')->where('id', $this->warehouse->id)->delete();
});

it('gives two receipts saved at the same moment for one customer two consecutive numbers', function () {
    $results = Race::run(__DIR__.'/number-worker.php', [
        'warehouse' => $this->warehouse->id,
        'customer' => $this->customer->id,
        'product' => $this->product->id,
        'user' => $this->user->id,
    ]);

    $numbers = array_map(fn (array $result) => substr($result['doc_no'], -6), array_values($results));
    sort($numbers);

    expect($numbers)->toBe(['000001', '000002'])
        ->and(DB::table('stock_transaction')->where('customer_id', $this->customer->id)->count())->toBe(2)
        ->and((int) DB::table('doc_counter')->where('customer_id', $this->customer->id)->where('scope', 'IN')->value('last_no'))->toBe(2);
});
