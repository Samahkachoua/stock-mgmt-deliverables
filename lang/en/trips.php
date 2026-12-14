<?php

// Trips (Outbound › Trips): a truck run carrying Delivery notes or Transfers.
return [
    'title' => 'Trips',
    'singular' => 'Trip',
    'subtitle' => 'Truck runs: the delivery notes or transfers each one carries, its driver, cost and whether it is paid.',
    'new' => 'New trip',
    'edit_title' => 'Edit trip :reference',
    'on_trip' => 'Trip',

    'fields' => [
        'type' => 'Trip for',
        'date' => 'Delivery date',
        'warehouse' => 'Warehouse',
        'driver' => 'Driver',
        'truck' => 'Truck',
        'phone' => 'Driver phone',
        'cost' => 'Cost',
        'payment_status' => 'Payment',
        'note' => 'Note',
    ],

    'types' => [
        'delivery' => 'Delivery notes',
        'transfer' => 'Transfers',
    ],

    'payment' => [
        'not_paid' => 'Not paid',
        'paid' => 'Paid',
    ],

    'storage' => [
        'count' => '{1} :status: 1 item|[2,*] :status: :count items',
        'not_set' => 'No storage status',
        'none' => 'Only services',
    ],

    'form' => [
        'subtitle' => 'Choose the customer, what the truck carries, the delivery date and the warehouse, then tick what goes on this truck.',
        'date_hint' => 'What leaves on this day is listed below.',
        'change_warning' => 'This unticks everything you ticked. Change to :value?',
        'change_confirm' => 'Change and clear',
        'change_keep' => 'Keep as it is',
        'type_fixed' => 'What a trip carries can’t be changed once it is saved.',
        'notes_heading' => 'Delivery notes',
        'notes_hint' => 'Dispatched or delivered delivery notes of this customer for this day, not on another trip.',
        'transfers_heading' => 'Transfers',
        'transfers_hint' => 'Transfers of this customer leaving this warehouse on this day, in transit or received, not on another trip.',
        'tick_all' => 'Tick all',
        'untick_all' => 'Untick all',
        'choose_customer_first' => 'Choose a customer to see their delivery notes.',
        'choose_customer_first_transfers' => 'Choose a customer to see their transfers.',
        'no_notes_title' => 'No delivery notes for this day',
        'no_notes_body' => 'Dispatch the delivery notes of this day first, or choose another date or warehouse.',
        'no_transfers_title' => 'No transfers for this day',
        'no_transfers_body' => 'Dispatch the transfers leaving this warehouse on this day first, or choose another date or warehouse.',
        'details' => 'Trip details',
        'choose_driver' => 'Choose a driver',
        'no_drivers' => 'No drivers yet.',
        'add_driver' => 'Add drivers in Settings',
        'note_placeholder' => 'Optional, e.g. second round in the afternoon',
        'nothing_ticked' => 'Nothing ticked yet',
        'notes_count' => '{1} 1 delivery note|[2,*] :count delivery notes',
        'transfers_count' => '{1} 1 transfer|[2,*] :count transfers',
    ],

    'notes' => [
        'to_warehouse' => 'To warehouse',
    ],

    'actions' => [
        'save' => 'Save trip',
        'edit' => 'Edit',
        'mark_paid' => 'Mark as paid',
        'mark_not_paid' => 'Mark as not paid',
    ],

    'details' => [
        'paid_on' => 'Paid on',
        'notes_heading' => '{0} Delivery notes|{1} 1 delivery note|[2,*] :count delivery notes',
        'transfers_heading' => '{0} Transfers|{1} 1 transfer|[2,*] :count transfers',
        'no_notes' => 'No delivery notes on this trip.',
        'no_transfers' => 'No transfers on this trip.',
        'note_no' => 'Delivery note',
        'transfer_no' => 'Transfer',
        'location' => 'Location',
        'items' => 'Items',
        'total' => 'Whole trip',
    ],

    'list' => [
        'trip' => 'Trip',
        'location' => 'Location',
        'note_no' => 'DN / Transfer #',
        'status' => 'Status',
        'notes' => 'On this trip',
        'notes_count' => '{0} None|{1} 1 note|[2,*] :count notes',
        'footer' => '{1} 1 trip|[2,*] :count trips',
        'empty_title' => 'No trips yet',
        'empty_body' => 'Use “New trip” to put the day’s delivery notes or transfers on a truck.',
    ],

    'filters' => [
        'driver' => 'Driver',
        'all_drivers' => 'All drivers',
        'all_types' => 'Delivery notes and transfers',
        'all_payments' => 'Paid and not paid',
        'delivery_from' => 'Delivery date from',
        'delivery_to' => 'Delivery date to',
        'search_placeholder' => 'Search trip, delivery note, transfer, driver or note',
    ],

    'feedback' => [
        'saved' => 'Trip :reference saved',
        'updated' => 'Trip :reference updated',
        'paid' => 'Trip :reference marked as paid',
        'not_paid' => 'Trip :reference marked as not paid',
        'fix_fields' => '{1} 1 field needs attention|[2,*] :count fields need attention',
    ],

    'errors' => [
        'cannot_create' => 'You don’t have permission to create trips.',
        'cannot_edit' => 'You don’t have permission to change this trip.',
        'customer_required' => 'Choose a customer.',
        'customer_locked' => 'A trip’s customer can’t be changed.',
        'type_required' => 'Choose what the trip carries: delivery notes or transfers.',
        'type_locked' => 'What a trip carries can’t be changed.',
        'warehouse_not_allowed' => 'Choose one of your warehouses.',
        'date_required' => 'Choose the delivery date.',
        'notes_required' => 'Tick at least one delivery note.',
        'transfers_required' => 'Tick at least one transfer.',
        'driver_required' => 'Choose a driver.',
        'cost_required' => 'Enter the cost.',
        'cost_invalid' => 'Enter the cost as a number, e.g. 300 or 450.50.',
        'note_too_long' => 'Keep the note under :max characters.',
        'payment_required' => 'Choose Paid or Not paid.',
        'note_elsewhere' => ':reference is not for this customer, warehouse and day.',
        'note_on_other_trip' => ':reference is already on trip :trip.',
        'note_not_available' => ':reference isn’t dispatched or delivered, or was cancelled meanwhile, and can’t be added.',
        'transfer_not_available' => ':reference isn’t in transit or received, or was cancelled meanwhile, and can’t be added.',
        'note_taken_meanwhile' => 'Something you ticked was just put on another trip. Check the list and save again.',
    ],

    'leave' => [
        'title_new' => 'Discard this new trip?',
        'title' => 'Discard your changes to :reference?',
    ],
];
