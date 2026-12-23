<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The daily tracker's reports (App\Reports\DailyTrackerReport, TrackerMonthlyReport, TrackerTransfersReport). */
    private const PERMISSIONS = [
        'report.daily_tracker.view' => 'View the daily tracker sheet',
        'report.tracker_monthly.view' => 'View the daily tracker monthly summary',
        'report.tracker_transfers.view' => 'View the unmatched transfers report',
    ];

    /** The roles that see every report, and data entry, which keeps the tracker. */
    private const ROLES = ['ADMIN', 'MANAGER', 'AUDITOR', 'DATA_ENTRY'];

    /**
     * Same as schema.sql; a database created from it already has them.
     */
    public function up(): void
    {
        $roles = DB::table('role')->whereIn('code', self::ROLES)->pluck('id');

        foreach (self::PERMISSIONS as $code => $description) {
            if (DB::table('permission')->where('code', $code)->exists()) {
                continue;
            }

            $id = DB::table('permission')->insertGetId(['code' => $code, 'description' => $description, 'module' => 'REPORT'], 'id');
            DB::table('role_permission')->insertOrIgnore($roles->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->values()->all());
        }

        Permissions::flush();
    }

    public function down(): void
    {
        $permissions = DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->select('id');
        DB::table('role_permission')->whereIn('permission_id', $permissions)->delete();
        DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->delete();

        Permissions::flush();
    }
};
