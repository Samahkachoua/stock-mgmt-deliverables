<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'trip.view' => 'View trips',
        'trip.create' => 'Create trips',
        'trip.edit' => 'Edit trips and their payment status',
    ];

    /** Trips go to the roles that manage drivers (and ADMIN). */
    private const ROLES = ['ADMIN', 'MANAGER', 'DATA_ENTRY'];

    /**
     * Trips (Outbound › Trips): a truck run for one customer, warehouse and
     * delivery date, with its driver, cost, note and payment status, carrying
     * Delivery notes (App\Services\Trips\TripService). Same as schema.sql.
     */
    public function up(): void
    {
        if (Schema::hasTable('trip')) {
            Permissions::flush();

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE trip (
                id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                doc_no            VARCHAR(50) NOT NULL UNIQUE,
                customer_id       BIGINT NOT NULL REFERENCES customer(id),
                warehouse_id      BIGINT NOT NULL REFERENCES warehouse(id),
                trip_date         DATE NOT NULL,
                driver_id         BIGINT NOT NULL REFERENCES driver(id),
                cost              NUMERIC(12,2) NOT NULL CHECK (cost >= 0),
                note              VARCHAR(255),
                payment_status    VARCHAR(10) NOT NULL DEFAULT 'NOT_PAID' CHECK (payment_status IN ('NOT_PAID', 'PAID')),
                paid_at           TIMESTAMPTZ,
                paid_by           BIGINT REFERENCES app_user(id),
                client_request_id UUID,
                created_by        BIGINT NOT NULL REFERENCES app_user(id),
                created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT uq_trip_client_request UNIQUE (client_request_id)
            );
            CREATE INDEX idx_trip_customer_date ON trip (customer_id, trip_date DESC);
            CREATE INDEX idx_trip_warehouse_date ON trip (warehouse_id, trip_date DESC);
            CREATE INDEX idx_trip_driver ON trip (driver_id);
            ALTER TABLE trip ENABLE ROW LEVEL SECURITY;

            CREATE TABLE trip_note (
                id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                trip_id         BIGINT NOT NULL REFERENCES trip(id),
                transaction_id  BIGINT NOT NULL REFERENCES stock_transaction(id),
                created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
                released_at     TIMESTAMPTZ
            );
            CREATE INDEX idx_trip_note_trip ON trip_note (trip_id) WHERE released_at IS NULL;
            CREATE UNIQUE INDEX uq_trip_note_active ON trip_note (transaction_id) WHERE released_at IS NULL;
            ALTER TABLE trip_note ENABLE ROW LEVEL SECURITY;
            SQL);

        $roles = DB::table('role')->whereIn('code', self::ROLES)->pluck('id');

        foreach (self::PERMISSIONS as $code => $description) {
            $id = DB::table('permission')->where('code', $code)->value('id')
                ?? DB::table('permission')->insertGetId(['code' => $code, 'description' => $description, 'module' => 'TRIP'], 'id');

            DB::table('role_permission')->insertOrIgnore($roles->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->values()->all());
        }

        Permissions::flush();
    }

    public function down(): void
    {
        $permissions = DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->select('id');
        DB::table('role_permission')->whereIn('permission_id', $permissions)->delete();
        DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->delete();
        DB::unprepared('DROP TABLE IF EXISTS trip_note; DROP TABLE IF EXISTS trip;');

        Permissions::flush();
    }
};
