{{--
    The card around a list: the filters and toolbar, then the table (CLAUDE.md "Filters bar").
    Not overflow-hidden: the Columns menu opens over its edge.
    <x-list-card>
        <x-filters-bar ... />
        <x-data-table ...>...</x-data-table>
    </x-list-card>
    No title when the list is the page's only content (the page title names it); `title`
    only when other content comes above it (Imports: "Past imports" under the import types).
--}}
@props(['title' => null])

<section data-list-card {{ $attributes->class([
    'flex min-w-0 flex-col gap-section rounded-xl border border-default bg-card p-card shadow-card xl:p-4 [&>.shadow-card]:shadow-none',
    // Phone: the table runs to the card's edges, so its rows keep their full width.
    'max-md:has-[>[data-table-card]]:pb-0 max-md:[&>[data-table-card]]:-mx-card max-md:[&>[data-table-card]]:rounded-t-none max-md:[&>[data-table-card]]:border-x-0 max-md:[&>[data-table-card]]:border-b-0',
]) }}>
    @if ($title !== null)
        <x-section-title>{{ $title }}</x-section-title>
    @endif

    {{ $slot }}
</section>
