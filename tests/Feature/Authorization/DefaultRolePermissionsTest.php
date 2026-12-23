<?php

use Illuminate\Support\Facades\DB;

/**
 * @return list<string>
 */
function permissionCodesForRole(string $roleCode): array
{
    return DB::table('role_permission')
        ->join('role', 'role.id', '=', 'role_permission.role_id')
        ->join('permission', 'permission.id', '=', 'role_permission.permission_id')
        ->where('role.code', $roleCode)
        ->pluck('permission.code')
        ->all();
}

it('adds the permissions missing from the base schema', function () {
    expect(DB::table('permission')->pluck('code')->all())
        ->toContain('stock.opening.create', 'stock.view', 'masterdata.manage', 'stock.in.cancel', 'stock.out.cancel', 'stock.opening.cancel')
        ->not->toContain('transaction.cancel', 'report.view')
        ->toContain('draft.in.create', 'draft.in.confirm', 'draft.out.create', 'draft.out.confirm');
});

it('grants every permission to ADMIN', function () {
    expect(permissionCodesForRole('ADMIN'))
        ->toEqualCanonicalizing(DB::table('permission')->pluck('code')->all());
});

/** Every role that sees stock and documents sees each type's list. */
const LIST_VIEWS = ['stock.in.view', 'stock.out.view', 'stock.transfer.view', 'stock.adjustment.view', 'stock.damage.view', 'stock.opening.view'];

/** Every role that sees the Stock page also sees Stock by expiry (its lots) and opens an item's stock. */
const STOCK_PAGES = ['stock.view', 'stock.item.view', 'report.stock_by_expiry.view'];

/** The trip reports: every role that sees reports, and the roles that work on trips. */
const TRIP_REPORTS = ['report.trip_cost.view', 'report.notes_without_trip.view'];

/** One permission per report (Stock on hand is stock.view, the audit log audit.view). */
const REPORT_VIEWS = [
    'report.stock_card.view', 'report.backdated_stock.view', 'report.expiry.view', 'report.dormant_stock.view', 'report.damage.view',
    'report.adjustments.view', 'report.transfers_in_transit.view', 'report.transfer_shortages.view',
    'report.delivery_differences.view', 'report.order_lines.view', 'report.delivery_note_lines.view',
    'report.draft_receipt_lines.view', 'report.receipt_lines.view', 'report.opening_balance_lines.view',
    ...TRIP_REPORTS,
    'report.daily_tracker.view', 'report.tracker_monthly.view', 'report.tracker_transfers.view',
];

/** Drivers (Settings › Drivers) and trips (Outbound › Trips): whoever manages master data. */
const DRIVERS_AND_TRIPS = ['driver.view', 'driver.create', 'driver.edit', 'driver.delete', 'trip.view', 'trip.create', 'trip.edit'];

/** Daily tracker: data entry keeps it up to date; managers also adjust, set openings and close months. Reopen: ADMIN. */
const TRACKER_ENTRY = ['pallet.view', 'pallet.create', 'pallet.edit', 'pallet.delete'];

/** The daily tracker's reports: every role that sees reports, and data entry. */
const TRACKER_REPORTS = ['report.daily_tracker.view', 'report.tracker_monthly.view', 'report.tracker_transfers.view'];

const TRACKER_MANAGE = [...TRACKER_ENTRY, 'pallet.adjust', 'pallet.opening', 'pallet.close'];

it('grants the default permissions to each role', function (string $role, array $expected) {
    expect(permissionCodesForRole($role))->toEqualCanonicalizing($expected);
})->with([
    'MANAGER' => ['MANAGER', [
        'stock.in.create', 'stock.out.create', 'stock.transfer.dispatch', 'stock.transfer.receive',
        'stock.damage.create', 'stock.damage.approve', 'stock.adjustment.create', 'stock.adjustment.approve',
        'stock.opening.create', ...STOCK_PAGES, ...REPORT_VIEWS, 'masterdata.manage',
        'product.manage', 'product.import', 'stock.in.cancel', 'stock.out.cancel', 'stock.opening.cancel',
        'draft.in.create', 'draft.in.confirm', 'draft.out.create', 'draft.out.confirm',
        'draft.in.view', 'draft.out.view', 'draft.in.cancel', 'draft.out.cancel', 'draft.out.activity', ...LIST_VIEWS,
        ...DRIVERS_AND_TRIPS, ...TRACKER_MANAGE,
    ]],
    'OPERATOR' => ['OPERATOR', [
        'stock.in.create', 'stock.out.create', 'stock.damage.create', 'stock.adjustment.create',
        'stock.transfer.dispatch', 'stock.transfer.receive', ...STOCK_PAGES,
        'draft.in.create', 'draft.out.create', 'draft.in.view', 'draft.out.view', 'draft.in.cancel', 'draft.out.cancel', 'draft.out.activity', ...LIST_VIEWS,
        'pallet.view', 'pallet.create',
    ]],
    'DATA_ENTRY' => ['DATA_ENTRY', ['product.manage', 'product.import', 'masterdata.manage', ...STOCK_PAGES, ...LIST_VIEWS, ...DRIVERS_AND_TRIPS, ...TRIP_REPORTS, ...TRACKER_ENTRY, ...TRACKER_REPORTS]],
    'AUDITOR' => ['AUDITOR', [...STOCK_PAGES, ...REPORT_VIEWS, 'audit.view', 'report.login_history.view', 'stock.in.cancel', 'stock.out.cancel', 'stock.opening.cancel', ...LIST_VIEWS, 'pallet.view']],
    'CUSTOMER' => ['CUSTOMER', [...STOCK_PAGES, 'draft.in.create', 'draft.out.create', 'draft.in.view', 'draft.out.view', 'draft.in.cancel', 'draft.out.cancel', 'draft.out.activity', ...LIST_VIEWS]],
]);
