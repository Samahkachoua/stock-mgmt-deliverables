<?php

namespace App\Mail;

use App\Support\Deliveries\DeliveryNotePdf;
use App\Support\StorageStatuses;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * An Order was confirmed: sends one warehouse address (Settings › Storage
 * emails) the Delivery note as a PDF with only the lines of its storage
 * statuses, "Please find the attached DN for your kind action". Subject and
 * file name are the note's number and branch, "DN-ACME-2026-000045 - Downtown".
 * Queued after the confirm is saved; built in the company's default language
 * when sent (App\Support\Deliveries\StorageEmailNotifier).
 */
class StorageGroupEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $statuses  storage_status codes whose lines this address gets
     * @param  bool  $updated  the note was changed after it was sent: this copy replaces it
     */
    public function __construct(public readonly string $transactionId, public readonly array $statuses, public readonly bool $updated = false)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        $customer = (string) DB::table('stock_transaction as t')
            ->join('customer as c', 'c.id', '=', 't.customer_id')
            ->where('t.id', $this->transactionId)
            ->value('c.name');

        return new Content(view: 'mail.storage-group', text: 'mail.storage-group-text', with: [
            'subject' => $this->subjectLine(),
            'body' => __($this->updated ? 'deliveries.storage_mail.updated_body' : 'deliveries.storage_mail.body'),
            'why' => __('deliveries.storage_mail.why', [
                'storages' => implode(', ', array_map(fn (string $code) => StorageStatuses::name($code) ?? $code, $this->statuses)),
                'customer' => $customer,
            ]),
        ]);
    }

    /** "DN-ACME-2026-000045 - Downtown", or "Updated: DN-…" for a changed note. */
    private function subjectLine(): string
    {
        $title = DeliveryNotePdf::title($this->transactionId);

        return $this->updated ? __('deliveries.storage_mail.updated_subject', ['title' => $title]) : $title;
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => DeliveryNotePdf::render($this->transactionId, $this->statuses), DeliveryNotePdf::filename($this->transactionId))
                ->withMime('application/pdf'),
        ];
    }
}
