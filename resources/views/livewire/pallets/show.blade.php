@use('App\Support\Pallets\PalletMovements')

<div class="flex flex-col gap-section">
    <x-page-header
        :title="$movement['title']"
        :subtitle="__('tracker.movement')"
        :back="PalletMovements::route()"
        :back-label="__('tracker.title')"
        :create="$canCreate ? [__('tracker.new'), PalletMovements::route('create')] : null"
    >
        @if ($closed)
            <x-slot:badge>
                <x-badge tone="cancelled" data-month-closed>
                    <x-icon name="lock" class="size-4" />
                    {{ __('tracker.details.month_closed') }}
                </x-badge>
            </x-slot:badge>
        @endif
        @if ($canEdit || $canDelete)
            <x-slot:actions>
                @if ($canEdit)
                    <a href="{{ PalletMovements::route('edit', $movementId) }}" wire:navigate class="flex h-control items-center gap-2 rounded-lg border border-control bg-card px-4 text-body font-semibold text-link shadow-card hover:bg-card-hover">
                        <x-icon name="edit" class="text-muted" />
                        {{ __('tracker.actions.edit') }}
                    </a>
                @endif
                @if ($canDelete)
                    <button type="button" wire:click="askDelete" class="flex h-control items-center gap-2 rounded-lg border border-control bg-card px-4 text-body font-semibold text-danger shadow-card hover:bg-card-hover">
                        <x-busy-icon name="delete" target="askDelete" />
                        {{ __('tracker.actions.delete') }}
                    </button>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>

    @if ($movement['notice'])
        <p class="flex items-center gap-2 rounded-lg border px-3 py-2 text-body font-semibold {{ config('ui.statuses.pending') }}" role="status" data-transfer-notice>
            <x-icon name="warning" class="size-4" />
            {{ $movement['notice'] }}
        </p>
    @endif

    <x-transaction-summary :rows="$movement['summary']" />

    <x-activity-list :entries="$movement['activity']" />

    <x-confirm-modal :confirm="$confirm" />
</div>
