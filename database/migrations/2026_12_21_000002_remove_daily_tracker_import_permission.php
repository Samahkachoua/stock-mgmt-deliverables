<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * pallet.import (Excel history of the daily tracker) had no screen: the
     * import is postponed, and Settings › Roles showed a permission that did
     * nothing. The import adds it again. Same as schema.sql.
     */
    public function up(): void
    {
        $permission = DB::table('permission')->where('code', 'pallet.import')->select('id');
        DB::table('role_permission')->whereIn('permission_id', $permission)->delete();
        DB::table('permission')->where('code', 'pallet.import')->delete();

        Permissions::flush();
    }

    public function down(): void
    {
        if (DB::table('permission')->where('code', 'pallet.import')->doesntExist()) {
            $id = DB::table('permission')->insertGetId(['code' => 'pallet.import', 'description' => 'Import daily tracker history from Excel', 'module' => 'PALLET'], 'id');
            DB::table('role_permission')->insert(['role_id' => DB::table('role')->where('code', 'ADMIN')->value('id'), 'permission_id' => $id]);
        }

        Permissions::flush();
    }
};
