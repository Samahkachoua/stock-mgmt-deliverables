@use('App\Support\Trips\Trips')

@php
    $paid = $trip['payment_status'] === \App\Models\Trip::PAID;
@endphp

<div class="flex flex-col gap-section">
    <x-page-header
        icon="local_shipping"
        :title="$trip['reference']"
        :subtitle="__('trips.singular')"
        :back="Trips::route()"
        :back-label="__('trips.title')"
        ltr
        :create="$canCreate ? [__('trips.new'), Trips::route('create')] : null"
    >
        <x-slot:badge>
            <x-badge :tone="Trips::paymentTone($trip['payment_status'])" data-payment-badge>{{ Trips::paymentLabel($trip['payment_status']) }}</x-badge>
        </x-slot:badge>
        <x-slot:actions>
            {{-- Primary action first. --}}
            @if ($canEdit)
                @if ($paid)
                    <x-submit-button target="markNotPaid" action="markNotPaid" icon="close" variant="outline">
                        {{ __('trips.actions.mark_not_paid') }}
                    </x-submit-button>
                @else
                    <x-submit-button target="markPaid" action="markPaid" icon="check_circle">
                        {{ __('trips.actions.mark_paid') }}
                    </x-submit-button>
                @endif
                <a href="{{ Trips::route('edit', $trip['reference']) }}" wire:navigate class="flex h-control items-center gap-2 rounded-lg border border-control bg-card px-4 text-body font-semibold text-link shadow-card hover:bg-card-hover">
                    <x-icon name="edit" class="text-muted" />
                    {{ __('trips.actions.edit') }}
                </a>
            @endif
            <a href="{{ Trips::route('print', $trip['reference']) }}" target="_blank" rel="noopener" class="flex h-control items-center gap-2 rounded-lg border border-control bg-card px-4 text-body font-semibold text-link shadow-card hover:bg-card-hover">
                <x-icon name="print" class="text-muted" />
                {{ __('transactions.details.print') }}
            </a>
        </x-slot:actions>
    </x-page-header>

    <x-transaction-summary :rows="$summary" />

    <x-trip-notes :notes="$trip['notes']" :storage="$trip['storage']" :transfer="$trip['type'] === \App\Models\Trip::TRANSFER" />

    <x-activity-list :entries="$trip['activity']" />
</div>
