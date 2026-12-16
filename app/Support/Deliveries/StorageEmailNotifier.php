<?php

namespace App\Support\Deliveries;

use App\Mail\StorageGroupEmail;
use App\Support\CcEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * When an Order is confirmed, sends its Delivery note to the customer's
 * storage emails (Settings › Storage emails): each address gets one email
 * with a PDF of only the lines whose item has one of its storage statuses.
 * Lines of items without a storage status go to nobody; an address with none
 * of its statuses on the note gets nothing. Each email has Settings ›
 * General's CC email in CC (App\Support\CcEmail), so that address gets a
 * copy of every PDF sent.
 *
 * Queued after the confirm is saved, in the company's default language (the
 * addresses have no account). A mail problem is logged and never stops the
 * Order from being confirmed.
 */
final class StorageEmailNotifier
{
    /**
     * @param  bool  $updated  a Confirmed note changed through its Order: the new copy replaces the one sent before
     */
    public function confirmed(string $transactionId, bool $updated = false): void
    {
        try {
            foreach ($this->recipients($transactionId) as $email => $statuses) {
                Mail::to($email)
                    ->cc(CcEmail::recipientsFor($email))
                    ->locale(config('app.locale'))
                    ->queue(new StorageGroupEmail($transactionId, $statuses, $updated));
            }
        } catch (Throwable $e) {
            Log::error('Storage emails not sent', ['transaction' => $transactionId, 'exception' => $e]);
        }
    }

    /**
     * Each active address of the note's customer => the storage statuses of
     * the note it gets (in the address's order); addresses with none are left out.
     *
     * @return array<string, list<string>>
     */
    public function recipients(string $transactionId): array
    {
        $customerId = DB::table('stock_transaction')->where('id', $transactionId)->value('customer_id');

        if ($customerId === null) {
            return [];
        }

        $present = DB::table('stock_transaction_line as l')
            ->join('product as p', 'p.id', '=', 'l.product_id')
            ->where('l.transaction_id', $transactionId)
            ->whereNotNull('p.storage_status')
            ->distinct()
            ->pluck('p.storage_status')
            ->map(fn ($code) => (string) $code)
            ->all();

        if ($present === []) {
            return [];
        }

        $recipients = [];

        $rows = DB::table('customer_storage_email')
            ->where('customer_id', $customerId)
            ->where('active', true)
            ->orderBy('id')
            ->get(['email', 'storage_statuses']);

        foreach ($rows as $row) {
            $statuses = array_values(array_intersect((array) json_decode((string) $row->storage_statuses, true), $present));

            if ($statuses !== []) {
                $recipients[(string) $row->email] = $statuses;
            }
        }

        return $recipients;
    }
}
