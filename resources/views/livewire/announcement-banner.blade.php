@use('App\Livewire\AnnouncementBanner')

{{--
    Active announcements for this user, above every page's content (the app layout).
    Newest first; the first few shown, the rest behind "Show :count more".
--}}
<div x-data="{ all: false }" @class(['flex flex-col gap-3 print:hidden', 'mb-section' => $announcements->isNotEmpty()])>
    @foreach ($announcements as $announcement)
        <div
            wire:key="announcement-{{ $announcement->id }}"
            data-announcement
            x-data="{ open: true }"
            x-show="open @if ($loop->index >= AnnouncementBanner::VISIBLE) && all @endif"
            @if ($loop->index >= AnnouncementBanner::VISIBLE) x-cloak @endif
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 translate-y-0"
            x-transition:leave-end="opacity-0 -translate-y-2"
        >
            <x-announcement
                :kind="$announcement->style"
                :title="$announcement->title()"
                :body="$announcement->body()"
                :dismiss="$announcement->id"
            />
        </div>
    @endforeach

    @if ($announcements->count() > AnnouncementBanner::VISIBLE)
        @php $more = $announcements->count() - AnnouncementBanner::VISIBLE; @endphp
        <button
            type="button"
            x-on:click="all = ! all"
            x-bind:aria-expanded="all.toString()"
            class="inline-flex h-control items-center gap-1 self-start rounded-lg px-2 text-body font-semibold text-brand hover:bg-card-hover"
        >
            <x-icon name="keyboard_arrow_down" class="size-5 transition-transform" x-bind:class="all && 'rotate-180'" />
            <span x-show="! all">{{ trans_choice('announcements.banner.more', $more, ['count' => \App\Support\Format::qty($more)]) }}</span>
            <span x-show="all" x-cloak>{{ __('announcements.banner.less') }}</span>
        </button>
    @endif
</div>
