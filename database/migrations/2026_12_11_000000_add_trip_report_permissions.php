<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Each trip report's permission (App\Reports\TripCostReport, NotesWithoutTripReport)
     * => [description, the trip permission whose roles also get it].
     */
    private const PERMISSIONS = [
        'report.trip_cost.view' => ['View the trip cost by driver report', 'trip.edit'],
        'report.notes_without_trip.view' => ['View the delivery notes without a trip report', 'trip.view'],
    ];

    /**
     * The trip reports' own permissions, given to ADMIN, MANAGER and AUDITOR
     * (who see every report) and to the roles that work on trips. Same as
     * schema.sql; a database created from it already has them.
     */
    public function up(): void
    {
        foreach (self::PERMISSIONS as $code => [$description, $tripPermission]) {
            if (DB::table('permission')->where('code', $code)->exists()) {
                continue;
            }

            // Like schema.sql: ADMIN, the roles that see every report, and the
            // trip roles. Never by "holds another report": trip costs are the
            // company's own, not for a customer role given reports by hand.
            $roles = DB::table('role')->whereIn('code', ['ADMIN', 'MANAGER', 'AUDITOR'])->pluck('id')
                ->merge(DB::table('role_permission as rp')
                    ->join('permission as p', 'p.id', '=', 'rp.permission_id')
                    ->where('p.code', $tripPermission)
                    ->pluck('rp.role_id'))
                ->unique();

            $permissionId = DB::table('permission')->insertGetId(
                ['code' => $code, 'description' => $description, 'module' => 'REPORT'],
                'id',
            );

            DB::table('role_permission')->insertOrIgnore($roles->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permissionId])->values()->all());
        }

        Permissions::flush();
    }

    public function down(): void
    {
        $codes = array_keys(self::PERMISSIONS);

        DB::table('role_permission')->whereIn('permission_id', DB::table('permission')->whereIn('code', $codes)->select('id'))->delete();
        DB::table('permission')->whereIn('code', $codes)->delete();

        Permissions::flush();
    }
};
