<?php

namespace App\Support\Deliveries;

use App\Support\Pdf\PdfMaker;
use App\Support\Transactions\Documents;
use App\Support\Transactions\TransactionTypes;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A Delivery note as a PDF: every line (the "Delivered" email to the branch
 * manager, DeliveryConfirmedEmail), or only the lines of some storage statuses
 * (the part one warehouse address handles, StorageGroupEmail). Same header,
 * number and summary as the printed note; built with mPDF, always light.
 * Laid out like the printed note (resources/views/pdf/delivery-note.blade.php
 * mirrors the print components). Named after the note and its branch:
 * "DN-ACME-2026-000045 - Downtown.pdf".
 */
final class DeliveryNotePdf
{
    /**
     * @param  list<string>|null  $statuses  storage_status codes whose lines are kept; null = every line
     */
    public static function render(string $transactionId, ?array $statuses = null): string
    {
        // Same page as the print view (layouts.print): A4, 12mm margins, no page numbers.
        $margins = ['margin_top' => 12, 'margin_bottom' => 12, 'margin_left' => 12, 'margin_right' => 12];

        return PdfMaker::render(self::html($transactionId, $statuses), self::title($transactionId), $margins + PdfMaker::printFonts(), pageNumbers: false);
    }

    /**
     * The page mPDF turns into the PDF.
     *
     * @param  list<string>|null  $statuses  storage_status codes whose lines are kept; null = every line
     */
    public static function html(string $transactionId, ?array $statuses = null): string
    {
        $document = self::document($transactionId);
        $ui = TransactionTypes::get('OUT');
        $lines = $statuses === null
            ? array_values($document['lines'])
            : array_values(array_filter($document['lines'], fn (array $line) => in_array($line['storage_code'] ?? null, $statuses, true)));
        $summary = array_values(array_filter(Documents::summary($ui, $document, print: true), fn (array $row) => filled($row['value'] ?? null)));

        return view('pdf.delivery-note', [
            'heading' => $ui->label('singular'),
            'document' => $document,
            'summary' => $summary,
            'lines' => $lines,
            'rtl' => PdfMaker::rtl(),
        ])->render();
    }

    /**
     * "DN-ACME-2026-000045 - Downtown.pdf", or "DN-ACME-2026-000045.pdf" without a branch.
     */
    public static function filename(string $transactionId): string
    {
        return self::title($transactionId).'.pdf';
    }

    /**
     * The note's number and branch, "DN-ACME-2026-000045 - Downtown" (the email subject too).
     */
    public static function title(string $transactionId): string
    {
        $row = DB::table('stock_transaction as t')
            ->leftJoin('customer_branch as b', 'b.id', '=', 't.customer_branch_id')
            ->where('t.id', $transactionId)
            ->first(['t.doc_no', 'b.name as branch']);

        if ($row === null) {
            throw new RuntimeException("Delivery note [$transactionId] not found.");
        }

        // Characters file systems refuse never reach the file name.
        $branch = trim((string) preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', (string) $row->branch));

        return $branch === '' ? (string) $row->doc_no : $row->doc_no.' - '.$branch;
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(string $transactionId): array
    {
        $reference = DB::table('stock_transaction')->where('id', $transactionId)->value('doc_no');
        $document = is_string($reference) ? Documents::find(TransactionTypes::get('OUT'), $reference) : null;

        return $document ?? throw new RuntimeException("Delivery note [$transactionId] not found.");
    }
}
