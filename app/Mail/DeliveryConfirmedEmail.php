<?php

namespace App\Mail;

use App\Support\Deliveries\DeliveryNotePdf;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Tells a branch's manager (customer_branch.manager_email) that the Delivery
 * note of their Order was delivered: a short message, with the Delivery note
 * attached as a PDF (DeliveryNotePdf, every line; what was delivered short or
 * instead is on its lines, as on the printed note). The manager has no
 * account, so there is no link. Queued after the delivery is saved; built in
 * the company's default language when sent (App\Support\Deliveries\DeliveryNotifier).
 */
class DeliveryConfirmedEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @var array{subject: string, intro: string, attached: string, why: string}|null */
    private ?array $note = null;

    public function __construct(public readonly string $transactionId)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->note()['subject']);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.delivery-confirmed', text: 'mail.delivery-confirmed-text', with: ['note' => $this->note()]);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => DeliveryNotePdf::render($this->transactionId), DeliveryNotePdf::filename($this->transactionId))
                ->withMime('application/pdf'),
        ];
    }

    /**
     * What the email says, read when it is sent.
     *
     * @return array{subject: string, intro: string, attached: string, why: string}
     */
    private function note(): array
    {
        if ($this->note !== null) {
            return $this->note;
        }

        $header = DB::table('stock_transaction as t')
            ->join('customer as c', 'c.id', '=', 't.customer_id')
            ->join('customer_branch as b', 'b.id', '=', 't.customer_branch_id')
            ->join('stock_draft as d', 'd.id', '=', 't.draft_id')
            ->where('t.id', $this->transactionId)
            ->first(['t.doc_no', 't.delivered_at', 'c.name as customer', 'b.name as branch', 'd.doc_no as order']);

        $params = ['reference' => $header->doc_no, 'order' => $header->order, 'branch' => $header->branch, 'customer' => $header->customer];

        return $this->note = [
            'subject' => __('deliveries.mail.subject', $params),
            'intro' => __('deliveries.mail.intro', $params + ['date' => Format::dateTime(CarbonImmutable::parse($header->delivered_at))]),
            'attached' => __('deliveries.mail.attached', $params),
            'why' => __('deliveries.mail.why', $params),
        ];
    }
}
