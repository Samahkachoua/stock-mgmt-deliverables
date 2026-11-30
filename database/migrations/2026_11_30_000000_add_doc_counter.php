<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Operation numbers per customer (DN-ACME-2026-000045): one counter per
     * scope (type code, DRAFT_IN / DRAFT_OUT) + customer + year, taken inside
     * the save transaction (App\Services\Stock\DocumentNumbers). doc_no grows
     * to 50 characters for the customer code; old_doc_no keeps the number an
     * operation had before `operations:renumber`. The setting
     * 'doc_numbers_reset_yearly' (Settings › General) decides whether a new
     * year starts again at 1. Same as schema.sql.
     */
    public function up(): void
    {
        if (Schema::hasTable('doc_counter')) {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE doc_counter (
                scope        VARCHAR(30) NOT NULL,
                customer_id  BIGINT NOT NULL REFERENCES customer(id) ON DELETE CASCADE,
                year         INT NOT NULL,
                last_no      BIGINT NOT NULL CHECK (last_no > 0),
                PRIMARY KEY (scope, customer_id, year)
            );
            ALTER TABLE doc_counter ENABLE ROW LEVEL SECURITY;

            ALTER TABLE stock_transaction ALTER COLUMN doc_no TYPE VARCHAR(50);
            ALTER TABLE stock_transaction ADD COLUMN old_doc_no VARCHAR(50) UNIQUE;
            ALTER TABLE stock_draft ALTER COLUMN doc_no TYPE VARCHAR(50);
            ALTER TABLE stock_draft ADD COLUMN old_doc_no VARCHAR(50) UNIQUE;

            INSERT INTO app_setting (key, value) VALUES ('doc_numbers_reset_yearly', 'false')
                ON CONFLICT (key) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM app_setting WHERE key = 'doc_numbers_reset_yearly';
            ALTER TABLE stock_draft DROP COLUMN IF EXISTS old_doc_no;
            ALTER TABLE stock_transaction DROP COLUMN IF EXISTS old_doc_no;
            DROP TABLE IF EXISTS doc_counter;
            SQL);
    }
};
