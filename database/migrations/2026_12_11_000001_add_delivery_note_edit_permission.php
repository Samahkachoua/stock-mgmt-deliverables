<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CODE = 'stock.out.edit';

    /**
     * Changing a Confirmed (not dispatched) Delivery note through its Order
     * (DraftService::editConfirmed()). Given to ADMIN only: other roles get it
     * by hand in Settings › Roles. Same as schema.sql; a database created from
     * it already has it.
     */
    public function up(): void
    {
        if (DB::table('permission')->where('code', self::CODE)->exists()) {
            return;
        }

        $permissionId = DB::table('permission')->insertGetId([
            'code' => self::CODE,
            'description' => 'Edit confirmed delivery notes (before dispatch), with their order',
            'module' => 'OUT',
        ], 'id');

        DB::table('role_permission')->insertOrIgnore(DB::table('role')->where('code', 'ADMIN')->pluck('id')
            ->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permissionId])
            ->values()
            ->all());

        Permissions::flush();
    }

    public function down(): void
    {
        DB::table('role_permission')->whereIn('permission_id', DB::table('permission')->where('code', self::CODE)->select('id'))->delete();
        DB::table('permission')->where('code', self::CODE)->delete();

        Permissions::flush();
    }
};
