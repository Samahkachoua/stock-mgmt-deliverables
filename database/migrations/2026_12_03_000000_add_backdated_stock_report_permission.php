<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CODE = 'report.backdated_stock.view';

    /**
     * The Backdated stock expiry report's own permission (App\Reports\BackdatedStockReport),
     * given to ADMIN and to every role that sees the Stock card report. Same as
     * schema.sql; a database created from it already has it.
     */
    public function up(): void
    {
        if (DB::table('permission')->where('code', self::CODE)->exists()) {
            Permissions::flush();

            return;
        }

        $roles = DB::table('role')->where('code', 'ADMIN')->pluck('id')
            ->merge(DB::table('role_permission as rp')
                ->join('permission as p', 'p.id', '=', 'rp.permission_id')
                ->where('p.code', 'report.stock_card.view')
                ->pluck('rp.role_id'))
            ->unique();

        $permissionId = DB::table('permission')->insertGetId(
            ['code' => self::CODE, 'description' => 'View the backdated stock expiry report', 'module' => 'REPORT'],
            'id',
        );

        DB::table('role_permission')->insertOrIgnore($roles->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $permissionId])->values()->all());

        Permissions::flush();
    }

    public function down(): void
    {
        DB::table('role_permission')->whereIn('permission_id', DB::table('permission')->where('code', self::CODE)->select('id'))->delete();
        DB::table('permission')->where('code', self::CODE)->delete();

        Permissions::flush();
    }
};
