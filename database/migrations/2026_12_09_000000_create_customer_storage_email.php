<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Warehouse emails by storage status (Settings › Storage emails): per
     * customer, an address and the storage statuses it handles. When an Order
     * is confirmed, each address gets the Delivery note with only the lines of
     * its statuses (App\Support\Deliveries\StorageEmailNotifier). Same as schema.sql.
     */
    public function up(): void
    {
        if (Schema::hasTable('customer_storage_email')) {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE customer_storage_email (
                id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                customer_id      BIGINT NOT NULL REFERENCES customer(id),
                email            VARCHAR(320) NOT NULL,
                storage_statuses JSONB NOT NULL
                    CHECK (jsonb_typeof(storage_statuses) = 'array' AND jsonb_array_length(storage_statuses) > 0),
                active           BOOLEAN NOT NULL DEFAULT TRUE,
                created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at       TIMESTAMPTZ NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX uq_customer_storage_email ON customer_storage_email (customer_id, lower(email));
            ALTER TABLE customer_storage_email ENABLE ROW LEVEL SECURITY;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS customer_storage_email;');
    }
};
