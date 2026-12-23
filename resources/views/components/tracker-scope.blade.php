{{--
    Customer, Warehouse and Storage status of a daily tracker form
    (App\Livewire\Pallets\Concerns\PicksScope), inside the form's grid.
    Warehouse is hidden for a user who has only one.
    <x-tracker-scope :customers="$customers" :warehouses="$warehouses" :storages="$storages" :warehouse-id="$warehouseId" />
--}}
@props(['customers', 'warehouses', 'storages', 'warehouseId'])

@php($known = array_key_exists($warehouseId, $warehouses))

<x-form.select model="customerId" :label="__('tracker.fields.customer')" :options="['' => __('transactions.form.choose_customer_option')] + $customers" required />

@if (count($warehouses) > 1 || ! $known)
    <x-form.select model="warehouseId" :label="__('tracker.fields.warehouse')" :options="($known ? [] : ['' => __('drafts.form.choose_warehouse')]) + $warehouses" required />
@endif

<x-form.select model="storageStatus" :label="__('tracker.fields.storage_status')" :options="['' => __('tracker.form.choose_storage')] + $storages" required />
