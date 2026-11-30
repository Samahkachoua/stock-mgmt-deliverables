<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Draft receipts no longer ask for a customer branch: only an Order (OUT)
     * has one. stock_draft.customer_branch_id becomes nullable, with a check
     * that an Order still has it. Draft receipts saved before keep theirs
     * (history); the app no longer shows or uses it.
     *
     * Same as schema.sql; a database created from it already has the check.
     */
    public function up(): void
    {
        if (DB::table('pg_constraint')->where('conname', 'ck_stock_draft_branch')->exists()) {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_draft ALTER COLUMN customer_branch_id DROP NOT NULL;

            ALTER TABLE stock_draft ADD CONSTRAINT ck_stock_draft_branch
                CHECK (transaction_type <> 'OUT' OR customer_branch_id IS NOT NULL);
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE stock_draft DROP CONSTRAINT IF EXISTS ck_stock_draft_branch');
        // Only possible while every draft still has a branch.
        DB::statement('ALTER TABLE stock_draft ALTER COLUMN customer_branch_id SET NOT NULL');
    }
};
