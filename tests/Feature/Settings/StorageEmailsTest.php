<?php

use App\Livewire\Settings\StorageEmails;
use App\Models\Customer;
use App\Models\CustomerStorageEmail;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Settings › Storage emails: per customer, an address and the storage
 * statuses it handles. Email required, valid, one per customer (any case);
 * at least one known status; a row stays with its customer.
 */

beforeEach(function () {
    $this->customer = Customer::factory()->create(['name' => 'Acme Foods']);
    $this->manager = userWithRole('MANAGER');
});

/**
 * @param  array<string, mixed>  $values
 */
function newStorageEmail(object $test, array $values): Testable
{
    $form = Livewire::actingAs($test->manager)->test(StorageEmails::class)->call('add')
        ->set('form.customer_id', $test->customer->id);

    foreach ($values as $field => $value) {
        $form->set('form.'.$field, $value);
    }

    return $form->call('save');
}

it('saves the email lower case with its statuses in display order, and records it', function () {
    newStorageEmail($this, ['email' => '  Frozen@WH.test ', 'storage_statuses' => ['FROZEN', 'AMBIENT']])
        ->assertHasNoErrors()
        ->assertDispatched('toast', fn (string $event, array $params) => $params['toast']['type'] === 'success');

    $row = CustomerStorageEmail::sole();
    $audit = DB::table('audit_log')->where('entity', 'customer_storage_email')->where('entity_id', $row->id)->sole();

    expect($row->email)->toBe('frozen@wh.test')
        ->and($row->storage_statuses)->toBe(['AMBIENT', 'FROZEN'])
        ->and($row->active)->toBeTrue()
        ->and($audit->action)->toBe('CREATE');
});

it('needs a valid email and at least one storage status', function () {
    newStorageEmail($this, ['email' => 'not-an-email', 'storage_statuses' => []])
        ->assertHasErrors(['form.email', 'form.storage_statuses']);

    newStorageEmail($this, ['email' => 'a@wh.test', 'storage_statuses' => ['HOT']])
        ->assertHasErrors(['form.storage_statuses.0']);

    expect(CustomerStorageEmail::count())->toBe(0);
});

it('keeps one row per email per customer, in any case', function () {
    CustomerStorageEmail::create(['customer_id' => $this->customer->id, 'email' => 'frozen@wh.test', 'storage_statuses' => ['FROZEN']]);

    newStorageEmail($this, ['email' => 'FROZEN@wh.test', 'storage_statuses' => ['CHILLED']])
        ->assertHasErrors(['form.email' => __('settings.storage_emails.errors.email_taken')]);

    // Another customer may use the same address.
    $this->customer = Customer::factory()->create();
    newStorageEmail($this, ['email' => 'frozen@wh.test', 'storage_statuses' => ['FROZEN']])->assertHasNoErrors();
});

it('edits the statuses of a saved email', function () {
    $row = CustomerStorageEmail::create(['customer_id' => $this->customer->id, 'email' => 'cold@wh.test', 'storage_statuses' => ['FROZEN']]);

    Livewire::actingAs($this->manager)->test(StorageEmails::class)
        ->call('edit', $row->id)
        ->assertSet('form.storage_statuses', ['FROZEN'])
        ->set('form.storage_statuses', ['FROZEN', 'CHILLED'])
        ->call('save')
        ->assertHasNoErrors();

    expect($row->fresh()->storage_statuses)->toBe(['CHILLED', 'FROZEN']);
});

it('lists the emails with their customer and statuses', function () {
    CustomerStorageEmail::create(['customer_id' => $this->customer->id, 'email' => 'cold@wh.test', 'storage_statuses' => ['FROZEN']]);

    Livewire::actingAs($this->manager)->test(StorageEmails::class)
        ->call('loadRows')
        ->assertSee('cold@wh.test')
        ->assertSee('Acme Foods')
        ->assertSee(__('items.storage.codes.FROZEN'));
});

it('is only for users who manage master data', function () {
    Livewire::actingAs(userWithRole('OPERATOR'))->test(StorageEmails::class)->assertForbidden();
});
