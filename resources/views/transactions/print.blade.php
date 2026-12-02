{{--
    A4 print of a transaction (any type), opened by the details page's Print
    button. Same summary and lines as the details page, in the print layout.
--}}
{{-- The PDF's file name: the reference, then the branch (delivery notes), e.g. "DN-ACME-2026-000045 - Downtown". --}}
<x-layouts.print
    :title="filled($document['branch'] ?? null) ? $document['reference'].' - '.$document['branch'] : $document['reference']"
    :heading="$ui->label('singular')"
>
    <x-print-summary :rows="\App\Support\Transactions\Documents::summary($ui, $document, print: true)" :reference="$document['reference']" />

    <x-print-lines-table :type="$ui" :lines="$document['lines']" />
</x-layouts.print>
