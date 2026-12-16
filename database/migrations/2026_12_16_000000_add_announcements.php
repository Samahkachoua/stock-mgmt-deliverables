<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, string> code => description */
    private const PERMISSIONS = [
        'announcement.view' => 'View announcements',
        'announcement.create' => 'Add announcements',
        'announcement.edit' => 'Edit announcements',
        'announcement.delete' => 'Delete announcements',
    ];

    /**
     * Settings › Announcements: a message shown as a banner at the top of
     * every page between a start and an end time, to everyone, to staff or to
     * customer users (all, or one customer's). ADMIN gets the permissions.
     *
     * Same as schema.sql; a database created from it already has all of this.
     */
    public function up(): void
    {
        if (Schema::hasTable('announcement')) {
            Permissions::flush();

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE announcement (
                id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                title_en    VARCHAR(120) NOT NULL,
                title_ar    VARCHAR(120),
                title_fr    VARCHAR(120),
                body_en     VARCHAR(1000) NOT NULL,
                body_ar     VARCHAR(1000),
                body_fr     VARCHAR(1000),
                style       VARCHAR(10) NOT NULL DEFAULT 'info',
                audience    VARCHAR(10) NOT NULL DEFAULT 'all',
                customer_id BIGINT REFERENCES customer(id),
                starts_at   TIMESTAMPTZ NOT NULL,
                ends_at     TIMESTAMPTZ NOT NULL,
                created_by  BIGINT NOT NULL REFERENCES app_user(id),
                created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT ck_announcement_style CHECK (style IN ('info', 'important', 'success')),
                CONSTRAINT ck_announcement_audience CHECK (audience IN ('all', 'staff', 'customers')),
                CONSTRAINT ck_announcement_dates CHECK (ends_at > starts_at),
                CONSTRAINT ck_announcement_customer CHECK (customer_id IS NULL OR audience = 'customers')
            );

            CREATE INDEX idx_announcement_active ON announcement (starts_at, ends_at);

            ALTER TABLE announcement ENABLE ROW LEVEL SECURITY;
            SQL);

        $admin = DB::table('role')->where('code', 'ADMIN')->value('id');

        foreach (self::PERMISSIONS as $code => $description) {
            $permissionId = DB::table('permission')->insertGetId(['code' => $code, 'description' => $description, 'module' => 'ANNOUNCEMENT'], 'id');

            if ($admin !== null) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $admin, 'permission_id' => $permissionId]);
            }
        }

        Permissions::flush();
    }

    public function down(): void
    {
        DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->delete();
        DB::unprepared('DROP TABLE IF EXISTS announcement');

        Permissions::flush();
    }
};
