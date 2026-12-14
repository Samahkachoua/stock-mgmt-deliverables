<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dispatching a Delivery note is only a status change: no driver is chosen
     * and no copy of a driver's details is kept on the note. driver_id stays
     * (optional, NULL by default). Same as schema.sql.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('stock_transaction', 'driver_name')) {
            return;
        }

        DB::statement('ALTER TABLE stock_transaction
            DROP COLUMN driver_name,
            DROP COLUMN driver_phone,
            DROP COLUMN truck_no,
            DROP COLUMN driver_licence_no,
            DROP COLUMN driver_national_id');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE stock_transaction
            ADD COLUMN IF NOT EXISTS driver_name VARCHAR(100),
            ADD COLUMN IF NOT EXISTS driver_licence_no VARCHAR(30),
            ADD COLUMN IF NOT EXISTS driver_national_id VARCHAR(30),
            ADD COLUMN IF NOT EXISTS driver_phone VARCHAR(30),
            ADD COLUMN IF NOT EXISTS truck_no VARCHAR(30)');
    }
};
