{{--
    A4 print of a trip, opened by the details page's Print button: the same
    summary and Delivery notes as the details page.
--}}
<x-layouts.print :title="$trip['reference']" :heading="__('trips.singular')">
    <x-print-summary :rows="\App\Support\Trips\Trips::summary($trip, print: true)" :reference="$trip['reference']" />

    <x-trip-notes :notes="$trip['notes']" :storage="$trip['storage']" :transfer="$trip['type'] === \App\Models\Trip::TRANSFER" print />
</x-layouts.print>
