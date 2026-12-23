{{--
    The end of a list's toolbar: "Rows per page" (x-per-page, only for a component using
    App\Livewire\Concerns\WithPerPage), then Columns, Excel and PDF.
    <x-list-tools :columns="$columns" list="delivery-note" exportable />
    `columns` + `list`: the Columns menu (x-list-columns); `exportable`: Excel and PDF.
    Phone: a block of its own under the search, two controls per row.
--}}
@props(['columns' => null, 'list' => null, 'exportable' => false])

<div data-list-tools {{ $attributes->class('ms-auto flex flex-wrap items-center gap-2 max-md:grid max-md:w-full max-md:grid-cols-2') }}>
    <x-per-page class="max-md:[&>div]:w-full max-md:[&_select]:w-full" />
    @if ($columns !== null && $list !== null)
        <x-list-columns :columns="$columns" :list="$list" />
    @endif
    <x-report.export-buttons :exportable="$exportable" />
</div>
