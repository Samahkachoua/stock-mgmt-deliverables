{{--
    One announcement banner (App\Models\Announcement; Settings › Announcements).
    <x-announcement kind="info" :title="..." :body="..." dismiss="12" />
    kind: info (blue) | important (amber) | success (green).
    `dismiss` = the id passed to the Livewire dismiss() action (inside an x-data with
    `open`), or null for no close button (the Settings preview).
    The message is plain text: line breaks kept, never HTML. Title and message use
    dir="auto", so an English fallback reads left-to-right on an Arabic page.
--}}
@props(['kind' => 'info', 'title' => '', 'body' => '', 'dismiss' => null])

@php
    // Full class names, so Tailwind finds them.
    $tones = [
        'info' => ['box' => 'border-status-transit-line border-s-status-transit-solid bg-status-transit-soft', 'icon' => 'bg-status-transit-solid'],
        'important' => ['box' => 'border-status-pending-line border-s-status-pending-solid bg-status-pending-soft', 'icon' => 'bg-status-pending-solid'],
        'success' => ['box' => 'border-status-completed-line border-s-status-completed-solid bg-status-completed-soft', 'icon' => 'bg-status-completed-solid'],
    ];
    $tone = $tones[$kind] ?? $tones['info'];
    $icon = \App\Models\Announcement::ICONS[$kind] ?? 'campaign';
@endphp

<section
    {{ $attributes->class(['flex items-start gap-3 rounded-xl border border-s-4 p-card shadow-card print:hidden', $tone['box']]) }}
    role="{{ $kind === 'important' ? 'alert' : 'status' }}"
    aria-label="{{ __('announcements.banner.label') }}"
>
    <span class="grid size-9 shrink-0 place-items-center rounded-lg text-on-status {{ $tone['icon'] }}" aria-hidden="true">
        <x-icon :name="$icon" class="size-5" />
    </span>

    <div class="min-w-0 flex-1 pt-0.5">
        <h2 dir="auto" class="text-start text-body font-bold text-fg break-words">{{ $title }}</h2>
        @if (trim((string) $body) !== '')
            <p dir="auto" class="mt-1 text-start text-body text-fg break-words">{!! nl2br(e($body)) !!}</p>
        @endif
        {{ $slot }}
    </div>

    @if ($dismiss !== null)
        {{-- Slides away first (the wrapper's `open`), then tells the server. --}}
        <button
            type="button"
            x-on:click="open = false; setTimeout(() => $wire.dismiss(@js((string) $dismiss)), 200)"
            class="-me-1 -mt-1 grid size-control shrink-0 place-items-center rounded-lg text-muted transition-colors hover:bg-card hover:text-fg focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/40"
            aria-label="{{ __('announcements.banner.close', ['title' => $title]) }}"
            title="{{ __('announcements.banner.close_short') }}"
        >
            <x-icon name="close" class="size-5" />
        </button>
    @endif
</section>
