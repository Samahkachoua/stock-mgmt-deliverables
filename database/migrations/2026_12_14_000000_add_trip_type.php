<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A trip carries Delivery notes or Transfers (leaving its warehouse),
     * never both: trip.trip_type. Trips made before carry Delivery notes.
     * Same as schema.sql; a database created from it already has the column.
     */
    public function up(): void
    {
        if (Schema::hasColumn('trip', 'trip_type')) {
            return;
        }

        DB::statement("ALTER TABLE trip ADD COLUMN trip_type VARCHAR(10) NOT NULL DEFAULT 'DELIVERY'
            CONSTRAINT ck_trip_type CHECK (trip_type IN ('DELIVERY', 'TRANSFER'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE trip DROP COLUMN IF EXISTS trip_type');
    }
};
