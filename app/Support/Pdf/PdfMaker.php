<?php

namespace App\Support\Pdf;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Language\LanguageToFont;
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

    /**
     * The font of a page that must look like its print view, as app.css picks
     * it: IBM Plex Sans Arabic in Arabic, Inter otherwise. Semibold is a family
     * of its own (mPDF knows only regular and bold). Needs printFonts().
     */
    public static function printFont(bool $semibold = false): string
    {
        return (self::rtl() ? 'plexarabic' : 'inter').($semibold ? 'semibold' : '');
    }

    /**
     * mPDF options that load those fonts (resources/fonts); Arabic letters on
     * an English or French page get the Arabic font.
     *
     * @return array<string, mixed>
     */
    public static function printFonts(): array
    {
        $arabic = ['useOTL' => 0xFF, 'useKashida' => 0];

        return [
            'fontDir' => [...(new ConfigVariables)->getDefaults()['fontDir'], resource_path('fonts')],
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + [
                'inter' => ['R' => 'Inter-Regular.ttf', 'B' => 'Inter-Bold.ttf'],
                'intersemibold' => ['R' => 'Inter-SemiBold.ttf', 'B' => 'Inter-SemiBold.ttf'],
                'plexarabic' => ['R' => 'IBMPlexSansArabic-Regular.ttf', 'B' => 'IBMPlexSansArabic-Bold.ttf'] + $arabic,
                'plexarabicsemibold' => ['R' => 'IBMPlexSansArabic-SemiBold.ttf', 'B' => 'IBMPlexSansArabic-SemiBold.ttf'] + $arabic,
            ],
            'default_font' => self::printFont(),
            'autoScriptToLang' => ! self::rtl(),
            'autoLangToFont' => ! self::rtl(),
            'languageToFont' => new class extends LanguageToFont
            {
                public function getLanguageOptions($llcc, $adobeCJK)
                {
                    return str_starts_with((string) $llcc, 'ar') || str_contains((string) $llcc, 'Arab')
                        ? [false, 'plexarabic']
                        : parent::getLanguageOptions($llcc, $adobeCJK);
                }
            },
        ];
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
