<x-settings.layout>
    <section class="rounded-xl border border-default bg-card shadow-card">
        <div class="flex flex-wrap items-start justify-between gap-4 p-card">
            <div>
                <x-section-title>{{ __('settings.users.heading') }}</x-section-title>
                <p class="mt-1 text-body text-muted">{{ __('settings.users.description') }}</p>
            </div>

            @if ($editing === null)
                <button
                    type="button"
                    wire:click="add"
                    class="flex h-control items-center gap-2 rounded-lg bg-brand px-4 text-body font-semibold text-on-brand shadow-card hover:bg-brand-add-hover focus:outline-none focus:ring-2 focus:ring-brand/40 focus:ring-offset-2 focus:ring-offset-card"
                >
                    <x-busy-icon name="add" target="add" />
                    {{ __('settings.users.add') }}
                </button>
            @endif
        </div>


        @if ($editing !== null)
            <form wire:submit="save" class="mx-card mb-card rounded-xl border border-default bg-surface p-card" novalidate>
                <h3 class="text-lead font-semibold text-fg">
                    {{ $editing === '' ? __('settings.users.new_heading') : __('settings.users.edit_heading', ['name' => $full_name]) }}
                </h3>

                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <x-form.input model="full_name" :label="__('settings.users.name')" required autofocus autocomplete="off" />
                    <x-form.input model="email" type="email" :label="__('settings.users.email')" ltr required autocomplete="off" />
                    <x-form.input
                        model="password"
                        type="password"
                        :label="__('settings.users.password')"
                        :hint="$editing === '' ? __('settings.users.password_hint_new') : __('settings.users.password_hint_edit')"
                        :required="$editing === ''"
                        autocomplete="new-password"
                    />
                    <x-form.select
                        model="preferred_lang"
                        :label="__('settings.users.language')"
                        :hint="__('settings.users.language_hint')"
                        :options="__('settings.users.language_names')"
                        required
                    />
                </div>

                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    @foreach ([
                        ['model' => 'roleIds', 'legend' => __('settings.users.roles'), 'hint' => __('settings.users.roles_hint'), 'options' => $this->roles->mapWithKeys(fn ($role) => [$role->id => $role->label()])],
                        ['model' => 'warehouseIds', 'legend' => __('settings.users.warehouses'), 'hint' => __('settings.users.warehouses_hint'), 'options' => $this->allWarehouses->mapWithKeys(fn ($warehouse) => [$warehouse->id => $warehouse->name.($warehouse->active ? '' : ' · '.__('settings.inactive'))])],
                    ] as $group)
                        <fieldset @error($group['model']) aria-invalid="true" aria-describedby="{{ $group['model'] }}-error" @enderror>
                            <legend class="text-body font-semibold text-fg">
                                {{ $group['legend'] }} <span class="text-danger" aria-hidden="true">*</span>
                            </legend>
                            <p class="mt-0.5 text-body text-muted">{{ $group['hint'] }}</p>
                            <div @class([
                                'mt-2 grid gap-x-4 rounded-lg border bg-card px-3 py-1 sm:grid-cols-2',
                                'border-danger' => $errors->has($group['model']),
                                'border-control' => ! $errors->has($group['model']),
                            ])>
                                @foreach ($group['options'] as $value => $text)
                                    <label wire:key="{{ $group['model'] }}-{{ $value }}" class="flex min-h-control cursor-pointer items-center gap-3">
                                        <input type="checkbox" wire:model.live="{{ $group['model'] }}" value="{{ $value }}" class="size-5 shrink-0 rounded border-control accent-brand">
                                        <span class="text-body text-fg">{{ $text }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @error($group['model'])
                                <p id="{{ $group['model'] }}-error" class="mt-1 text-body text-danger" role="alert">{{ $message }}</p>
                            @enderror
                        </fieldset>
                    @endforeach
                </div>

                {{-- Where this person's forms, lists and reports start (there is no warehouse in the top bar). --}}
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <x-form.select
                        model="defaultWarehouseId"
                        :label="__('settings.users.default_warehouse')"
                        :hint="__('settings.users.default_warehouse_hint')"
                        :options="['' => __('settings.users.choose_default_warehouse')] + $this->allWarehouses->whereIn('id', array_map('strval', $warehouseIds))->pluck('name', 'id')->all()"
                        :disabled="$warehouseIds === []"
                        required
                    />
                </div>

                {{-- The customer's own staff: linked to that customer, and optionally to some of its branches. --}}
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <x-form.select
                        model="customerId"
                        :label="__('settings.users.customer')"
                        :hint="__('settings.users.customer_hint')"
                        :options="['' => __('settings.users.staff')] + $this->customers"
                    />
                    @if ($customerId !== '')
                        <fieldset @error('branchIds.*') aria-invalid="true" @enderror>
                            <legend class="text-body font-semibold text-fg">{{ __('settings.users.branches') }}</legend>
                            <p class="mt-0.5 text-body text-muted">{{ __('settings.users.branches_hint') }}</p>
                            @if ($this->customerBranches->isEmpty())
                                <p class="mt-2 text-body text-muted">{{ __('settings.users.no_branches') }}</p>
                            @else
                                <div class="mt-2 grid gap-x-4 rounded-lg border border-control bg-card px-3 py-1 sm:grid-cols-2">
                                    @foreach ($this->customerBranches as $branch)
                                        <label wire:key="branch-{{ $branch->id }}" class="flex min-h-control cursor-pointer items-center gap-3">
                                            <input type="checkbox" wire:model.live="branchIds" value="{{ $branch->id }}" class="size-5 shrink-0 rounded border-control accent-brand">
                                            <span class="text-body text-fg">{{ $branch->name }}{{ $branch->active ? '' : ' · '.__('settings.inactive') }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                            @error('branchIds.*')
                                <p class="mt-1 text-body text-danger" role="alert">{{ $message }}</p>
                            @enderror
                        </fieldset>
                    @endif
                </div>

                <label class="mt-4 flex min-h-control cursor-pointer items-center gap-3">
                    <input type="checkbox" wire:model.live="active" class="size-5 rounded border-control accent-brand">
                    <span class="text-body text-fg">{{ __('settings.users.can_sign_in') }}</span>
                </label>
                @error('active')
                    <p class="ms-8 text-body text-danger" role="alert">{{ $message }}</p>
                @enderror

                {{-- Only for people who can confirm that kind of draft: the email is sent to them alone. --}}
                @if ($this->confirmsOrders)
                    <label class="mt-2 flex min-h-control cursor-pointer items-center gap-3">
                        <input type="checkbox" wire:model="notifyNewOrders" aria-describedby="notify-new-orders-hint" class="size-5 rounded border-control accent-brand">
                        <span class="text-body text-fg">{{ __('settings.users.notify_new_orders') }}</span>
                    </label>
                    <p id="notify-new-orders-hint" class="ms-8 text-body text-muted">{{ __('settings.users.notify_new_orders_hint') }}</p>
                @endif
                @if ($this->confirmsDraftReceipts)
                    <label class="mt-2 flex min-h-control cursor-pointer items-center gap-3">
                        <input type="checkbox" wire:model="notifyDraftReceipts" aria-describedby="notify-draft-receipts-hint" class="size-5 rounded border-control accent-brand">
                        <span class="text-body text-fg">{{ __('settings.users.notify_draft_receipts') }}</span>
                    </label>
                    <p id="notify-draft-receipts-hint" class="ms-8 text-body text-muted">{{ __('settings.users.notify_draft_receipts_hint') }}</p>
                @endif
                {{-- Adjustments / Damage over the approval limit: requests for approvers, results for requesters. --}}
                @if ($this->approvesRequests)
                    <label class="mt-2 flex min-h-control cursor-pointer items-center gap-3">
                        <input type="checkbox" wire:model="notifyApprovals" aria-describedby="notify-approvals-hint" class="size-5 rounded border-control accent-brand">
                        <span class="text-body text-fg">{{ __('settings.users.notify_approvals') }}</span>
                    </label>
                    <p id="notify-approvals-hint" class="ms-8 text-body text-muted">{{ __('settings.users.notify_approvals_hint') }}</p>
                @endif
                @if ($this->makesRequests)
                    <label class="mt-2 flex min-h-control cursor-pointer items-center gap-3">
                        <input type="checkbox" wire:model="notifyApprovalResults" aria-describedby="notify-approval-results-hint" class="size-5 rounded border-control accent-brand">
                        <span class="text-body text-fg">{{ __('settings.users.notify_approval_results') }}</span>
                    </label>
                    <p id="notify-approval-results-hint" class="ms-8 text-body text-muted">{{ __('settings.users.notify_approval_results_hint') }}</p>
                @endif

                <div class="mt-4 flex flex-wrap justify-end gap-3">
                    {{-- An existing account: email the same link as "Forgot password?". --}}
                    @if ($editing !== '')
                        <button
                            type="button"
                            wire:click="sendResetLink('{{ $editing }}')"
                            wire:loading.attr="disabled"
                            wire:target="sendResetLink"
                            class="me-auto inline-flex h-control items-center gap-2 rounded-lg border border-control bg-card px-4 text-body font-semibold text-link hover:bg-card-hover disabled:opacity-50"
                        >
                            <x-icon name="mail" class="size-4" />
                            {{ __('settings.users.send_reset_link') }}
                        </button>
                    @endif
                    <button type="button" wire:click="cancel" class="h-control rounded-lg border border-control bg-card px-4 text-body font-semibold text-link hover:bg-card-hover">
                        {{ __('settings.cancel') }}
                    </button>
                    <x-submit-button target="save" icon="check" :disabled="$errors->any()" class="min-w-30">
                        {{ __('settings.save') }}
                    </x-submit-button>
                </div>
            </form>
        @endif

        <x-status-tabs :tabs="$tabs" :current="$status" class="mx-card mb-3" />

        <div data-list-toolbar class="flex px-card pb-3 print:hidden">
            <x-per-page class="ms-auto" />
        </div>

        <x-table-loading target="perPage, gotoPage, nextPage, previousPage" class="border-t border-default">
        <div class="relative overflow-x-auto">
            <table data-striped class="cards w-full text-table xl:min-w-[760px]">
                <thead>
                    <tr class="h-thead border-b border-default bg-card text-table font-semibold text-fg">
                        <th scope="col" class="px-edge text-start">{{ __('settings.users.name') }}</th>
                        <th scope="col" class="px-cell text-start">{{ __('settings.users.roles') }}</th>
                        <th scope="col" data-priority="2" class="px-cell text-start">{{ __('settings.users.warehouses') }}</th>
                        <th scope="col" class="px-cell text-start">{{ __('settings.status') }}</th>
                        <th scope="col" class="px-edge text-end"><span class="sr-only">{{ __('settings.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-default">
                    @foreach ($this->users as $user)
                        <tr wire:key="user-{{ $user->id }}" class="h-13 hover:bg-row-hover">
                            <td data-card="title" class="px-edge py-cell-y">
                                <div class="font-semibold text-fg">{{ $user->full_name }}</div>
                                <div class="text-muted"><span dir="ltr">{{ $user->email }}</span></div>
                                @if ($user->isCustomerUser())
                                    {{-- The customer's own staff, and the branches they work for. --}}
                                    <div class="mt-0.5 text-small text-muted">
                                        <bdi class="font-semibold text-fg">{{ $this->customers[$user->customer_id] ?? '' }}</bdi>
                                        @if ($user->branches->isNotEmpty())
                                            · <bdi>{{ $user->branches->sortBy('name')->pluck('name')->implode(', ') }}</bdi>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td data-label="{{ __('settings.users.roles') }}" class="px-cell py-cell-y">
                                <div class="flex flex-wrap gap-1.5 max-md:justify-end">
                                    @forelse ($user->roles->sortBy('name') as $role)
                                        <span class="inline-flex h-badge items-center rounded-md border border-default bg-card-hover px-2 text-small font-semibold text-fg">{{ $role->label() }}</span>
                                    @empty
                                        <span class="text-muted">{{ __('settings.users.no_roles') }}</span>
                                    @endforelse
                                </div>
                            </td>
                            <td data-label="{{ __('settings.users.warehouses') }}" data-priority="2" class="px-cell py-cell-y">
                                <div class="flex flex-wrap gap-1.5 max-md:justify-end">
                                    @forelse ($user->warehouses->sortBy('name') as $warehouse)
                                        @php
                                            $isDefault = (string) $user->default_warehouse_id === $warehouse->id;
                                        @endphp
                                        {{-- The default warehouse is outlined and named for screen readers. --}}
                                        <span dir="ltr" title="{{ $warehouse->name }}{{ $isDefault ? ' · '.__('settings.users.default_warehouse') : '' }}" @class([
                                            'tabular rounded px-1.5 py-0.5 text-small font-semibold tracking-wide',
                                            'bg-card-hover text-muted' => ! $isDefault,
                                            'border border-brand text-fg' => $isDefault,
                                        ])>{{ $warehouse->code }}@if ($isDefault)<span class="sr-only"> ({{ __('settings.users.default_warehouse') }})</span>@endif</span>
                                    @empty
                                        <span class="text-muted">{{ __('settings.users.no_warehouses') }}</span>
                                    @endforelse
                                </div>
                            </td>
                            <td data-card="badge" class="px-cell py-cell-y">
                                <x-master-data.active-badge :active="$user->active" />
                            </td>
                            <td class="px-edge py-cell-y text-end">
                                <button
                                    type="button"
                                    wire:click="edit('{{ $user->id }}')"
                                    data-bs-toggle="tooltip"
                                    data-bs-title="{{ __('settings.edit') }}"
                                    class="inline-grid size-control place-items-center rounded-lg text-link hover:bg-brand-soft"
                                >
                                    <x-busy-icon name="edit" target="edit('{{ $user->id }}')" class="size-4" />
                                    <span class="sr-only">{{ __('settings.edit') }} {{ $user->full_name }}</span>
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-data-table.pagination :paginator="$this->users" />
        </x-table-loading>
    </section>

    <x-confirm-modal :confirm="$confirm" />
</x-settings.layout>
