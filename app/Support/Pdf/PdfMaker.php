<?php

namespace App\Support\Pdf;

use Mpdf\Mpdf;

/**
 * The one place PDFs are made (mPDF: it shapes Arabic, dompdf doesn't):
 * A4, the shared font, right to left in Arabic, page numbers in the footer.
 * Used by report exports (App\Reports\Export\Exporter) and the Delivery note
 * sent by email (App\Support\Deliveries\DeliveryNotePdf).
 */
final class PdfMaker
{
    /** Covers Arabic and Latin. */
    public const FONT = 'dejavusans';

    /**
     * The PDF's bytes.
     *
     * @param  array<string, mixed>  $options  mPDF options over the defaults (e.g. 'format' => 'A4-L')
     * @param  bool  $pageNumbers  "1 / 3" in the footer (reports); a printed operation has none
     */
    public static function render(string $html, string $title, array $options = [], bool $pageNumbers = true): string
    {
        $mpdf = new Mpdf($options + [
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => self::FONT,
            'tempDir' => self::tempDir(),
            'margin_top' => 14,
            'margin_bottom' => 14,
            'margin_left' => 10,
            'margin_right' => 10,
        ]);
        $mpdf->SetTitle($title);
        $mpdf->SetDirectionality(self::rtl() ? 'rtl' : 'ltr');
        if ($pageNumbers) {
            $mpdf->SetFooter('{PAGENO} / {nbpg}');
        }
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    public static function rtl(): bool
    {
        return app()->getLocale() === 'ar';
    }

    private static function tempDir(): string
    {
        $dir = storage_path('framework/cache/mpdf');

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }
}
