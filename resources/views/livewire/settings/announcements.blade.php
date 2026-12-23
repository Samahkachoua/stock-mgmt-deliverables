@use('App\Livewire\Settings\Announcements')
@use('App\Models\Announcement')
@use('App\Support\Format')

@php
    // Buttons follow AnnouncementPolicy; the component checks it again on every action.
    $canAdd = auth()->user()->can('create', Announcement::class);
    $canEdit = auth()->user()->can('update', new Announcement);
    $canDelete = auth()->user()->can('delete', new Announcement);
    $stateTones = ['scheduled' => 'transit', 'active' => 'completed', 'ended' => 'cancelled'];
    $styleDots = ['info' => 'bg-status-transit-solid', 'important' => 'bg-status-pending-solid', 'success' => 'bg-status-completed-solid'];
@endphp

<x-settings.layout>
    <x-list-card>
        <x-master-data.header
            :heading="__('announcements.heading')"
            :description="__('announcements.description')"
            :add-label="$canAdd ? __('announcements.add') : null"
            :editing="$editing"
        />

        @if ($editing !== null)
            @php
                // Shown in the language this user works in, English when that one is empty (as users see it).
                $locale = app()->getLocale();
                $previewTitle = filled($form['title_'.$locale] ?? null) ? $form['title_'.$locale] : ($form['title_en'] ?: __('announcements.preview_title'));
                $previewBody = filled($form['body_'.$locale] ?? null) ? $form['body_'.$locale] : ($form['body_en'] ?: __('announcements.preview_body'));
            @endphp
            <x-master-data.editor :heading="$editing === '' ? __('announcements.new_heading') : __('announcements.edit_heading', ['name' => $form['title_en']])">
                {{-- Title and message per language: English is required and shown when a language is empty. --}}
                <div x-data="{ lang: 'en' }" class="md:col-span-2">
                    <div class="flex flex-wrap gap-2" role="tablist" aria-label="{{ __('announcements.languages') }}">
                        @foreach (Announcements::LANGUAGES as $lang)
                            @php $hasError = $errors->has('form.title_'.$lang) || $errors->has('form.body_'.$lang); @endphp
                            <button
                                type="button"
                                role="tab"
                                id="announcement-tab-{{ $lang }}"
                                aria-controls="announcement-panel-{{ $lang }}"
                                x-on:click="lang = '{{ $lang }}'"
                                x-bind:aria-selected="(lang === '{{ $lang }}').toString()"
                                x-bind:class="lang === '{{ $lang }}' ? 'border-brand bg-brand text-on-brand' : 'border-control bg-card text-fg hover:bg-card-hover'"
                                class="inline-flex h-control items-center gap-2 rounded-lg border px-3 text-body font-semibold"
                            >
                                {{ __('announcements.language.'.$lang) }}
                                @if ($lang === 'en')
                                    <span class="text-danger" aria-hidden="true">*</span>
                                @endif
                                @if ($hasError)
                                    <span class="size-2 rounded-full bg-danger" aria-hidden="true"></span>
                                    <span class="sr-only">{{ __('announcements.language_has_errors') }}</span>
                                @endif
                            </button>
                        @endforeach
                    </div>

                    @foreach (Announcements::LANGUAGES as $lang)
                        <div
                            id="announcement-panel-{{ $lang }}"
                            role="tabpanel"
                            aria-labelledby="announcement-tab-{{ $lang }}"
                            x-show="lang === '{{ $lang }}'"
                            @if ($lang !== 'en') x-cloak @endif
                            class="mt-3 grid gap-4"
                        >
                            <x-form.input
                                model="form.title_{{ $lang }}"
                                :label="__('announcements.title')"
                                :hint="$lang === 'en' ? null : __('announcements.optional_language')"
                                maxlength="{{ Announcements::MAX['title'] }}"
                                :required="$lang === 'en'"
                                dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}"
                            />
                            <x-form.textarea
                                model="form.body_{{ $lang }}"
                                :label="__('announcements.body')"
                                maxlength="{{ Announcements::MAX['body'] }}"
                                rows="3"
                                :required="$lang === 'en'"
                                dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}"
                            />
                        </div>
                    @endforeach
                </div>

                {{-- Style: the banner's colour and icon. --}}
                <fieldset class="md:col-span-2">
                    <legend class="mb-1 block text-body font-semibold text-fg">{{ __('announcements.style') }}</legend>
                    <div class="flex flex-wrap gap-2">
                        @foreach (Announcement::STYLES as $style)
                            <label
                                wire:key="style-{{ $style }}"
                                @class([
                                    'inline-flex h-control cursor-pointer items-center gap-2 rounded-lg border px-3 text-body font-semibold text-fg has-focus-visible:ring-2 has-focus-visible:ring-brand/40',
                                    'border-brand bg-card-hover' => $form['style'] === $style,
                                    'border-control bg-card hover:bg-card-hover' => $form['style'] !== $style,
                                ])
                            >
                                <input type="radio" wire:model.live="form.style" value="{{ $style }}" class="sr-only">
                                <span class="grid size-6 place-items-center rounded-md text-on-status {{ $styleDots[$style] }}" aria-hidden="true">
                                    <x-icon :name="Announcement::ICONS[$style]" class="size-4" />
                                </span>
                                {{ __('announcements.styles.'.$style) }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <x-form.select
                    model="form.audience"
                    :label="__('announcements.audience')"
                    :options="collect(Announcement::AUDIENCES)->mapWithKeys(fn ($a) => [$a => __('announcements.audiences.'.$a)])->all()"
                    required
                />
                @if ($form['audience'] === 'customers')
                    <x-form.select model="form.customer_id" :label="__('announcements.customer')" :options="$this->customerOptions()" />
                @else
                    <div class="hidden md:block" aria-hidden="true"></div>
                @endif

                <x-form.input model="form.starts_at" type="datetime-local" :label="__('announcements.starts_at')" :hint="__('announcements.time_zone_hint', ['zone' => \App\Support\CompanyTime::zone()])" ltr required class="tabular" />
                <x-form.input model="form.ends_at" type="datetime-local" :label="__('announcements.ends_at')" ltr required class="tabular" />

                <x-slot:after>
                    <div class="mt-4">
                        <p class="mb-2 text-small font-semibold text-muted">{{ __('announcements.preview') }}</p>
                        <x-announcement :kind="$form['style']" :title="$previewTitle" :body="$previewBody" />
                    </div>
                </x-slot:after>
            </x-master-data.editor>
        @endif

        @php
            $columns = array_filter([
                'title' => ['label' => __('announcements.title'), 'card' => 'title'],
                'state' => ['label' => __('settings.status')],
                'style' => ['label' => __('announcements.style'), 'priority' => 2],
                'audience' => ['label' => __('announcements.audience')],
                'starts_at' => ['label' => __('announcements.starts_at')],
                'ends_at' => ['label' => __('announcements.ends_at')],
                'delete' => $canDelete ? ['label' => ''] : null,
            ]);
        @endphp

        <x-status-tabs :tabs="$tabs" :current="$status" />

        <x-filters-bar :search-placeholder="__('announcements.search')" :columns="$columns" list="settings-announcements" exportable />

        <x-data-table
            :columns="$columns"
            :paginator="$rows"
            :loading="! $rowsLoaded"
            loading-target="search, resetFilters, gotoPage, nextPage, previousPage, loadRows, save"
            :empty-title="($search !== '' || $status !== '') ? __('transactions.list.no_matches_title') : __('announcements.empty_title')"
            :empty-body="($search !== '' || $status !== '') ? __('transactions.list.no_matches_body') : ($canAdd ? __('announcements.empty') : __('announcements.empty_read_only'))"
        >
            <x-slot:empty-action>
                @if ($search !== '' || $status !== '')
                    <x-empty-action action="resetFilters" icon="filter_alt_off" :label="__('transactions.filters.reset')" />
                @elseif ($canAdd)
                    <x-empty-action action="add" icon="add" :label="__('announcements.add')" primary />
                @endif
            </x-slot:empty-action>
            @foreach ($rows as $announcement)
                @php $state = $announcement->state(); @endphp
                <x-data-table.row wire:key="announcement-{{ $announcement->id }}" :action="$canEdit ? 'edit(\''.$announcement->id.'\')' : null" :label="__('settings.edit').' '.$announcement->title_en">
                    <x-data-table.cell col="title">
                        <span class="font-semibold text-fg">{{ $announcement->title_en }}</span>
                    </x-data-table.cell>
                    <x-data-table.cell col="state">
                        <x-badge :tone="$stateTones[$state]">{{ __('announcements.states.'.$state) }}</x-badge>
                    </x-data-table.cell>
                    <x-data-table.cell col="style" class="text-fg">
                        <span class="inline-flex items-center gap-2">
                            <span class="size-2.5 rounded-full {{ $styleDots[$announcement->style] ?? '' }}" aria-hidden="true"></span>
                            {{ __('announcements.styles.'.$announcement->style) }}
                        </span>
                    </x-data-table.cell>
                    <x-data-table.cell col="audience" class="text-fg">
                        {{ __('announcements.audiences.'.$announcement->audience).($announcement->customer ? ' · '.$announcement->customer->name : '') }}
                    </x-data-table.cell>
                    <x-data-table.cell col="starts_at" class="text-fg tabular">{{ Format::dateTime($announcement->starts_at) }}</x-data-table.cell>
                    <x-data-table.cell col="ends_at" class="text-fg tabular">{{ Format::dateTime($announcement->ends_at) }}</x-data-table.cell>
                    @if ($canDelete)
                        <x-data-table.cell col="delete" align="end" class="relative z-10">
                            {{-- Above the row's stretched edit button, so it gets its own clicks. --}}
                            <button
                                type="button"
                                wire:click="askDelete('{{ $announcement->id }}')"
                                data-bs-toggle="tooltip"
                                data-bs-title="{{ __('announcements.delete') }}"
                                class="inline-grid size-control place-items-center rounded-lg text-danger hover:bg-danger-soft"
                            >
                                <x-busy-icon name="delete" target="askDelete('{{ $announcement->id }}')" class="size-4" />
                                <span class="sr-only">{{ __('announcements.delete') }} {{ $announcement->title_en }}</span>
                            </button>
                        </x-data-table.cell>
                    @endif
                </x-data-table.row>
            @endforeach
        </x-data-table>
    </x-list-card>

    <x-confirm-modal :confirm="$confirm" />
</x-settings.layout>
