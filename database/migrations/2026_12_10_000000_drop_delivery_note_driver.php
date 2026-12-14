<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Delivery note has no driver: trips (later) will carry it. Drivers stay
     * in Settings › Drivers. Same as schema.sql.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('stock_transaction', 'driver_id')) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS idx_stock_transaction_driver');
        DB::statement('ALTER TABLE stock_transaction DROP COLUMN driver_id');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE stock_transaction ADD COLUMN IF NOT EXISTS driver_id BIGINT REFERENCES driver(id)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_stock_transaction_driver ON stock_transaction (driver_id) WHERE driver_id IS NOT NULL');
    }
};
