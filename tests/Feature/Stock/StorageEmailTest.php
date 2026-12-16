<?php

use App\Mail\StorageGroupEmail;
use App\Models\Customer;
use App\Models\CustomerStorageEmail;
use App\Models\Product;
use App\Models\StockTransaction;
use App\Models\Unit;
use App\Services\Stock\DraftService;
use App\Support\CcEmail;
use App\Support\Deliveries\DeliveryNotePdf;
use App\Support\Deliveries\StorageEmailNotifier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Stock;

/*
 * When an Order is confirmed, each storage email of the customer (Settings ›
 * Storage emails) gets the Delivery note as a PDF with only the lines of its
 * storage statuses. Items without a status, and statuses without an address,
 * are sent to nobody.
 */

beforeEach(function () {
    Mail::fake();
    $this->stock = Stock::create();
    $pc = Unit::where('code', 'PC')->value('id');

    // BEANS Ambient; ICE Frozen; MILK Cool (nobody handles Cool); SOAP without a status.
    $this->stock->items['BEANS']->update(['storage_status' => 'AMBIENT']);
    foreach (['ICE' => ['Ice Cream', 'FROZEN'], 'MILK' => ['Fresh Milk', 'COOL'], 'SOAP' => ['Hand Soap', null]] as $code => [$name, $storage]) {
        $product = Product::create([
            'customer_id' => $this->stock->customer->id, 'sku' => $code, 'name_en' => $name,
            'base_unit_id' => $pc, 'track_expiry' => false, 'track_serial' => false, 'storage_status' => $storage,
        ]);
        $product->units()->create(['unit_id' => $pc, 'factor_to_base' => 1, 'is_default' => true]);
        $this->stock->items[$code] = $product;
    }

    $this->stock->post('IN', array_map(fn (string $code) => $this->stock->line($code, 50), ['BEANS', 'ICE', 'MILK', 'SOAP']));

    $this->frozen = CustomerStorageEmail::create(['customer_id' => $this->stock->customer->id, 'email' => 'frozen@wh.test', 'storage_statuses' => ['FROZEN']]);
    $this->ambient = CustomerStorageEmail::create(['customer_id' => $this->stock->customer->id, 'email' => 'dry@wh.test', 'storage_statuses' => ['AMBIENT', 'CHILLED']]);
});

function confirmMixedOrder(Stock $stock): StockTransaction
{
    return $stock->confirmOrder(array_map(fn (string $code) => $stock->line($code, 5), ['BEANS', 'ICE', 'MILK', 'SOAP']));
}

it('sends each storage email the delivery note with only its own lines', function () {
    $note = confirmMixedOrder($this->stock);

    expect(Mail::queued(StorageGroupEmail::class))->toHaveCount(2);
    Mail::assertQueued(StorageGroupEmail::class, fn (StorageGroupEmail $mail) => $mail->hasTo('frozen@wh.test') && $mail->transactionId === $note->id && $mail->statuses === ['FROZEN']);
    // Chilled is ticked too, but the note has no chilled lines.
    Mail::assertQueued(StorageGroupEmail::class, fn (StorageGroupEmail $mail) => $mail->hasTo('dry@wh.test') && $mail->statuses === ['AMBIENT']);

    $frozen = DeliveryNotePdf::html($note->id, ['FROZEN']);
    $dry = DeliveryNotePdf::html($note->id, ['AMBIENT']);

    expect($frozen)->toContain($note->doc_no, 'Ice Cream')->not->toContain('Canned Beans', 'Fresh Milk', 'Hand Soap')
        ->and($dry)->toContain($note->doc_no, 'Canned Beans')->not->toContain('Ice Cream', 'Fresh Milk', 'Hand Soap');
});

it('names the PDF and the subject after the delivery note and its branch', function () {
    $note = confirmMixedOrder($this->stock);
    $mail = new StorageGroupEmail($note->id, ['FROZEN']);

    expect(DeliveryNotePdf::filename($note->id))->toBe($note->doc_no.' - Main branch.pdf')
        ->and($mail->envelope()->subject)->toBe($note->doc_no.' - Main branch')
        ->and($mail->render())->toContain(e(__('deliveries.storage_mail.body')))
        ->and(DeliveryNotePdf::render($note->id, ['FROZEN']))->toStartWith('%PDF');

    $attachments = $mail->attachments();
    expect($attachments)->toHaveCount(1)
        ->and($attachments[0]->as)->toBe($note->doc_no.' - Main branch.pdf')
        ->and($attachments[0]->mime)->toBe('application/pdf');
});

it('sends nothing to inactive addresses, other customers or statuses not on the note', function () {
    $this->frozen->update(['active' => false]);
    $other = Customer::factory()->create();
    CustomerStorageEmail::create(['customer_id' => $other->id, 'email' => 'other@wh.test', 'storage_statuses' => ['AMBIENT', 'FROZEN']]);
    CustomerStorageEmail::create(['customer_id' => $this->stock->customer->id, 'email' => 'deep@wh.test', 'storage_statuses' => ['DEEP_FROZEN']]);

    $note = confirmMixedOrder($this->stock);

    expect(app(StorageEmailNotifier::class)->recipients($note->id))->toBe(['dry@wh.test' => ['AMBIENT']]);
    expect(Mail::queued(StorageGroupEmail::class))->toHaveCount(1);
});

it('sends nothing when the customer has no storage emails', function () {
    CustomerStorageEmail::query()->delete();

    confirmMixedOrder($this->stock);

    Mail::assertNotQueued(StorageGroupEmail::class);
});

it('sends nothing when only items without a storage status are ordered', function () {
    $this->stock->confirmOrder([$this->stock->line('SOAP', 5)]);

    Mail::assertNotQueued(StorageGroupEmail::class);
});

it('sends nothing until the order is confirmed', function () {
    $this->stock->order([$this->stock->line('ICE', 5)]);

    Mail::assertNotQueued(StorageGroupEmail::class);
});

it('confirms the order even when the emails can’t be queued', function () {
    Log::spy();
    $draft = $this->stock->order([$this->stock->line('ICE', 5)]);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('mail server down'));

    $note = app(DraftService::class)->confirm($draft, $this->stock->user)[0];

    expect($note->fresh()->status)->toBe('CONFIRMED');
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'Storage emails not sent')->once();
});

it('writes the PDF right to left in Arabic', function () {
    $note = confirmMixedOrder($this->stock);

    app()->setLocale('ar');

    expect(DeliveryNotePdf::html($note->id, ['FROZEN']))->toContain('dir="rtl"', $note->doc_no);
});

it('copies Settings › General’s CC email on every storage email', function () {
    CcEmail::set('ops@company.test', null);

    confirmMixedOrder($this->stock);

    expect(Mail::queued(StorageGroupEmail::class))->toHaveCount(2);
    Mail::assertQueued(StorageGroupEmail::class, fn (StorageGroupEmail $mail) => $mail->hasTo('frozen@wh.test') && $mail->hasCc('ops@company.test'));
    Mail::assertQueued(StorageGroupEmail::class, fn (StorageGroupEmail $mail) => $mail->hasTo('dry@wh.test') && $mail->hasCc('ops@company.test'));

    CcEmail::flush();
});

it('sends storage emails without a CC when none is set, and never to the same address twice', function () {
    confirmMixedOrder($this->stock);
    Mail::assertQueued(StorageGroupEmail::class, fn (StorageGroupEmail $mail) => $mail->cc === []);

    expect(CcEmail::recipientsFor('a@b.test'))->toBe([]);
    CcEmail::set('Frozen@WH.test', null);
    expect(CcEmail::recipientsFor('frozen@wh.test'))->toBe([])
        ->and(CcEmail::recipientsFor('dry@wh.test'))->toBe(['frozen@wh.test']);

    CcEmail::flush();
});
