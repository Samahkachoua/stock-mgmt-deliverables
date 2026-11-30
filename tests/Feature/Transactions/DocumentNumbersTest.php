<?php

use App\Livewire\Settings\Customers;
use App\Livewire\Settings\General;
use App\Models\Customer;
use App\Services\Stock\DocumentNumbers;
use App\Services\Stock\Exceptions\InsufficientStock;
use App\Support\DocNumbering;
use App\Support\Transactions\TransactionTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Stock;

/*
 * Operation numbers per customer: DN-ACME-2026-000045. Each customer has its
 * own counter per kind of operation (doc_counter); Settings › General decides
 * whether a new year starts again at 1 (off by default).
 */

beforeEach(function () {
    $this->stock = Stock::create();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    DocNumbering::flush();
});

it('numbers each customer and each kind of operation on its own', function () {
    $year = CarbonImmutable::now('Asia/Beirut')->year;

    $first = $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);
    $second = $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);
    $damage = $this->stock->post('DAMAGE', [$this->stock->line('BEANS', 1)], by: $this->stock->user, reason: 'HANDLING');
    $order = $this->stock->order([$this->stock->line('BEANS', 2)]);

    // Another customer starts its own series.
    $nova = Customer::factory()->create(['code' => 'NOVA']);
    $other = DB::transaction(fn () => app(DocumentNumbers::class)->forTransaction(TransactionTypes::get('IN'), $nova->id, $year));

    expect($first->doc_no)->toBe("REC-ACME-$year-000001")
        ->and($second->doc_no)->toBe("REC-ACME-$year-000002")
        ->and($damage->doc_no)->toBe("DMG-ACME-$year-000001")
        ->and($order->doc_no)->toBe("ORD-ACME-$year-000001")
        ->and($other)->toBe("REC-NOVA-$year-000001");
});

it('gives the number back when the save fails', function () {
    $year = CarbonImmutable::now('Asia/Beirut')->year;

    expect(fn () => $this->stock->post('DAMAGE', [$this->stock->line('BEANS', 5)], by: $this->stock->user, reason: 'HANDLING'))
        ->toThrow(InsufficientStock::class);

    $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);

    expect($this->stock->post('DAMAGE', [$this->stock->line('BEANS', 1)], by: $this->stock->user, reason: 'HANDLING')->doc_no)
        ->toBe("DMG-ACME-$year-000001");
});

it('keeps counting into the new year unless the yearly restart is on', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 12:00', 'Asia/Beirut'));
    $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);
    $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-02 12:00', 'Asia/Beirut'));
    expect($this->stock->post('IN', [$this->stock->line('BEANS', 10)])->doc_no)->toBe('REC-ACME-2027-000003');

    // Turned on during 2027: this year's series goes on (no number given twice)...
    DocNumbering::set(true, null);
    expect($this->stock->post('IN', [$this->stock->line('BEANS', 10)])->doc_no)->toBe('REC-ACME-2027-000004');

    // ...and 2028 starts again at 1.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-03 12:00', 'Asia/Beirut'));
    expect($this->stock->post('IN', [$this->stock->line('BEANS', 10)])->doc_no)->toBe('REC-ACME-2028-000001');
});

it('lets admins switch the yearly restart in Settings › General, off by default', function () {
    $admin = userWithRole('ADMIN');

    expect(DocNumbering::resetsYearly())->toBeFalse();

    Livewire::actingAs($admin)->test(General::class)
        ->assertSet('resetYearly', false)
        ->assertSee(__('settings.general.reset_yearly'))
        ->set('resetYearly', true)
        ->call('save')
        ->assertHasNoErrors();

    $row = DB::table('app_setting')->where('key', 'doc_numbers_reset_yearly')->first();

    expect($row->value)->toBe('true')
        ->and($row->updated_by)->toBe($admin->id)
        ->and(DocNumbering::resetsYearly())->toBeTrue();
});

it('writes customer codes in a number in upper case, with only letters, digits and dashes', function () {
    expect(DocumentNumbers::format('DN', 'acme foods', 2026, 7))->toBe('DN-ACME-FOODS-2026-000007')
        ->and(DocumentNumbers::code(' b&b '))->toBe('B-B');
});

it('accepts only letters, digits and dashes in a customer code', function () {
    $this->actingAs(userWithRole('ADMIN'));

    Livewire::test(Customers::class)
        ->call('add')
        ->set('form.name', 'Slash Foods')
        ->set('form.code', 'SL/1')
        ->call('save')
        ->assertHasErrors(['form.code' => 'regex']);
});

it('opens a document and a draft by the new number, and finds them by it', function () {
    $receipt = $this->stock->post('IN', [$this->stock->line('BEANS', 10)]);
    $order = $this->stock->order([$this->stock->line('BEANS', 2)]);

    $this->actingAs($this->stock->user)
        ->get(TransactionTypes::get('IN')->route('show', $receipt->doc_no))
        ->assertOk()
        ->assertSee($receipt->doc_no);

    $this->get(route('orders.show', $order->doc_no))->assertOk();
});
