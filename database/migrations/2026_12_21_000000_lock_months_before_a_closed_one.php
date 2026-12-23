<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Daily tracker: a closed month also locks every month before it, closed
     * itself or not (a month without movements needs no close of its own).
     * Otherwise a movement added there would change the closed month's
     * balance. Same as schema.sql; replacing a function needs no guard.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_pallet_period_lock() RETURNS TRIGGER AS $$
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM fn_pallet_month_lock(OLD.warehouse_id, FALSE);
                END IF;
                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM fn_pallet_month_lock(NEW.warehouse_id, FALSE);
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') AND EXISTS (
                    SELECT 1 FROM pallet_month_close
                     WHERE warehouse_id = OLD.warehouse_id AND reopened_at IS NULL
                       AND month >= date_trunc('month', OLD.movement_date)::date) THEN
                    RAISE EXCEPTION 'Pallet month closed: warehouse=%, month=%', OLD.warehouse_id, date_trunc('month', OLD.movement_date)::date;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') AND EXISTS (
                    SELECT 1 FROM pallet_month_close
                     WHERE warehouse_id = NEW.warehouse_id AND reopened_at IS NULL
                       AND month >= date_trunc('month', NEW.movement_date)::date) THEN
                    RAISE EXCEPTION 'Pallet month closed: warehouse=%, month=%', NEW.warehouse_id, date_trunc('month', NEW.movement_date)::date;
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $$ LANGUAGE plpgsql;
            SQL);
    }

    public function down(): void
    {
        // The stricter lock stays: 2026_12_17_000000_create_daily_tracker drops the function with its tables.
    }
};
