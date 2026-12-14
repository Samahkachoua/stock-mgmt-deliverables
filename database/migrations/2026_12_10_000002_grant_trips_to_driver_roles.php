<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TRIPS = ['trip.view', 'trip.create', 'trip.edit'];

    /**
     * Trips go to every role that sees drivers, custom roles included (e.g. an
     * "Owner" role made in Settings › Roles): 2026_12_10_000001 gave them only
     * to the built-in roles. Data only; schema.sql seeds just the built-in
     * roles, which already have them. Safe to run again.
     */
    public function up(): void
    {
        $roles = DB::table('role_permission as rp')
            ->join('permission as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.code', 'driver.view')
            ->pluck('rp.role_id')
            ->merge(DB::table('role')->where('code', 'ADMIN')->pluck('id'))
            ->unique();

        $permissions = DB::table('permission')->whereIn('code', self::TRIPS)->pluck('id');

        DB::table('role_permission')->insertOrIgnore(
            $roles->crossJoin($permissions)->map(fn (array $pair) => ['role_id' => $pair[0], 'permission_id' => $pair[1]])->values()->all(),
        );

        Permissions::flush();
    }

    public function down(): void
    {
        // Grants are kept: removing them could take trips away from roles given them by hand.
    }
};
