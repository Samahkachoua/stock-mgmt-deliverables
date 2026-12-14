{{--
    A4 print of a draft receipt / order, opened by the details page's Print
    button: the same summary and lines as the details page.
--}}
{{-- The PDF's file name: the reference, then the branch (orders), e.g. "ORD-ACME-2026-000045 - Downtown". --}}
<x-layouts.print
    :title="filled($draft['branch'] ?? null) ? $draft['reference'].' - '.$draft['branch'] : $draft['reference']"
    :heading="$kind->label('singular')"
>
    <x-print-summary :rows="\App\Support\Drafts\DraftDocuments::summary($kind, $draft, print: true)" :reference="$draft['reference']" />

    <x-print-lines-table :lines="$draft['lines']" :expiry="$kind->printsExpiry()" />
</x-layouts.print>
