<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Daily tracker permissions and the roles that get each (ADMIN gets all). Same as schema.sql. */
    private const PERMISSIONS = [
        'pallet.view' => ['View the daily tracker', ['MANAGER', 'DATA_ENTRY', 'OPERATOR', 'AUDITOR']],
        'pallet.create' => ['Add daily tracker movements', ['MANAGER', 'DATA_ENTRY', 'OPERATOR']],
        'pallet.edit' => ['Edit daily tracker movements (open months)', ['MANAGER', 'DATA_ENTRY']],
        'pallet.adjust' => ['Adjust pallets after a count', ['MANAGER']],
        'pallet.opening' => ['Set the opening pallets', ['MANAGER']],
        'pallet.import' => ['Import daily tracker history from Excel', []],
        'pallet.close' => ['Close a month of the daily tracker', ['MANAGER']],
        'pallet.reopen' => ['Reopen a closed month of the daily tracker', []],
        'pallet.delete' => ['Delete daily tracker movements (open months)', ['MANAGER', 'DATA_ENTRY']],
    ];

    /**
     * Daily tracker (pallet movements per warehouse + customer + storage
     * status, their daily balance and month close;
     * App\Services\Pallets\PalletLedgerService). Same as schema.sql.
     */
    public function up(): void
    {
        if (Schema::hasTable('pallet_movement')) {
            Permissions::flush();

            return;
        }

        DB::unprepared(<<<'SQL'
            -- The kinds of movement, as data (CLAUDE.md rule 4).
            --   document_type:     the operation it links (transaction_type.code); NULL for
            --                      the Opening and adjustments.
            --   document_statuses: statuses that operation may have when linked.
            --   is_opening:        the scope's starting pallets: counted in the balance,
            --                      shown as Opening, never as In (nor handling, nor billing).
            --   is_adjustment:     a count's difference: changes the balance, not In / Out.
            CREATE TABLE pallet_movement_type (
                code               VARCHAR(20) PRIMARY KEY,
                direction          VARCHAR(3) NOT NULL CHECK (direction IN ('IN', 'OUT')),
                document_type      VARCHAR(30) REFERENCES transaction_type(code),
                document_statuses  VARCHAR(30)[],
                is_opening         BOOLEAN NOT NULL DEFAULT FALSE,
                is_adjustment      BOOLEAN NOT NULL DEFAULT FALSE,
                display_order      SMALLINT NOT NULL,
                CONSTRAINT ck_pallet_type_kind CHECK (NOT (is_opening AND is_adjustment)),
                CONSTRAINT ck_pallet_type_document CHECK ((document_type IS NULL) = (is_opening OR is_adjustment)),
                CONSTRAINT ck_pallet_type_statuses CHECK ((document_type IS NULL) = (document_statuses IS NULL))
            );

            CREATE TABLE pallet_movement (
                id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                movement_date       DATE NOT NULL,                 -- a day in the company time zone
                warehouse_id        BIGINT NOT NULL REFERENCES warehouse(id),
                customer_id         BIGINT NOT NULL REFERENCES customer(id),
                storage_status      VARCHAR(20) NOT NULL REFERENCES storage_status(code),
                movement_type       VARCHAR(20) NOT NULL REFERENCES pallet_movement_type(code),
                transaction_id      BIGINT REFERENCES stock_transaction(id),
                external_doc_no     VARCHAR(50),                   -- imported rows whose operation isn't in the system
                other_warehouse_id  BIGINT REFERENCES warehouse(id), -- a transfer's other side; set by the trigger
                pallets             INTEGER NOT NULL DEFAULT 0 CHECK (pallets >= 0),
                loose_boxes         INTEGER NOT NULL DEFAULT 0 CHECK (loose_boxes >= 0),
                pieces              INTEGER NOT NULL DEFAULT 0 CHECK (pieces >= 0),
                cbm                 NUMERIC(10,3) CHECK (cbm >= 0),
                pallets_wrapped     INTEGER NOT NULL DEFAULT 0 CHECK (pallets_wrapped >= 0),
                handled_pallets     INTEGER NOT NULL DEFAULT 0 CHECK (handled_pallets >= 0), -- handled only, not stored
                overtime            INTEGER NOT NULL DEFAULT 0 CHECK (overtime >= 0),
                counted_pallets     INTEGER CHECK (counted_pallets >= 0), -- adjustment: what was counted
                system_pallets      INTEGER,                       -- adjustment: the balance when it was saved
                reason_code         VARCHAR(30) CHECK (reason_code IN ('STOCK_COUNT_VARIANCE', 'LOSS_THEFT', 'DATA_ENTRY_CORRECTION', 'IMPORT_RECONCILE', 'OTHER')),
                remarks             VARCHAR(255),
                source              VARCHAR(10) NOT NULL DEFAULT 'MANUAL' CHECK (source IN ('MANUAL', 'IMPORT')),
                import_job_id       BIGINT REFERENCES import_job(id),
                -- Submission token of the form that created it: the same form submitted twice saves one row.
                client_request_id   UUID,
                created_by          BIGINT NOT NULL REFERENCES app_user(id),
                created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_by          BIGINT REFERENCES app_user(id),
                updated_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
                deleted_at          TIMESTAMPTZ,
                deleted_by          BIGINT REFERENCES app_user(id),
                delete_reason       VARCHAR(255),
                CONSTRAINT uq_pallet_movement_client_request UNIQUE (client_request_id),
                -- Wrapping, handled-only pallets and overtime come with pallets or boxes, never alone.
                CONSTRAINT ck_pallet_movement_extras
                    CHECK ((pallets_wrapped = 0 AND handled_pallets = 0 AND overtime = 0) OR pallets > 0 OR loose_boxes > 0),
                CONSTRAINT ck_pallet_movement_external
                    CHECK (external_doc_no IS NULL OR (source = 'IMPORT' AND transaction_id IS NULL)),
                CONSTRAINT ck_pallet_movement_deleted
                    CHECK (deleted_at IS NULL OR (deleted_by IS NOT NULL AND delete_reason IS NOT NULL))
            );

            CREATE INDEX idx_pallet_movement_scope ON pallet_movement (warehouse_id, customer_id, storage_status, movement_date) WHERE deleted_at IS NULL;
            CREATE INDEX idx_pallet_movement_date ON pallet_movement (movement_date DESC, id DESC) WHERE deleted_at IS NULL;
            CREATE INDEX idx_pallet_movement_transaction ON pallet_movement (transaction_id) WHERE transaction_id IS NOT NULL;
            -- An operation gets one movement per type, warehouse and storage status (a
            -- Delivery note with frozen and ambient goods: two).
            CREATE UNIQUE INDEX uq_pallet_movement_doc ON pallet_movement (transaction_id, movement_type, warehouse_id, storage_status)
                WHERE transaction_id IS NOT NULL AND deleted_at IS NULL;
            -- One Opening per scope.
            CREATE UNIQUE INDEX uq_pallet_opening ON pallet_movement (warehouse_id, customer_id, storage_status)
                WHERE movement_type = 'OPENING' AND deleted_at IS NULL;

            -- Daily totals per scope, only for days with movements: a cache rebuilt by
            -- fn_pallet_recalc, never written anywhere else. A day without movements
            -- keeps the closing of the last day before it.
            --   opening:  the previous closing, plus the scope's Opening on its day.
            --   pallets_in / pallets_out: receipts, deliveries and transfers (no Opening,
            --   no adjustment); adjusted: the adjustments' net (+/-).
            --   closing = opening + pallets_in - pallets_out + adjusted.
            CREATE TABLE pallet_day (
                warehouse_id    BIGINT NOT NULL REFERENCES warehouse(id),
                customer_id     BIGINT NOT NULL REFERENCES customer(id),
                storage_status  VARCHAR(20) NOT NULL REFERENCES storage_status(code),
                day             DATE NOT NULL,
                opening         INTEGER NOT NULL,
                pallets_in      INTEGER NOT NULL,
                pallets_out     INTEGER NOT NULL,
                adjusted        INTEGER NOT NULL,
                closing         INTEGER NOT NULL CHECK (closing >= 0),
                boxes_in        INTEGER NOT NULL,
                boxes_out       INTEGER NOT NULL,
                pieces_in       INTEGER NOT NULL,
                pieces_out      INTEGER NOT NULL,
                cbm_in          NUMERIC(12,3) NOT NULL,
                cbm_out         NUMERIC(12,3) NOT NULL,
                wrapped         INTEGER NOT NULL,
                handled         INTEGER NOT NULL,
                overtime        INTEGER NOT NULL,
                entries         INTEGER NOT NULL,
                PRIMARY KEY (warehouse_id, customer_id, storage_status, day)
            );

            -- Month close, per warehouse: a closed month's movements can't be added,
            -- changed or deleted. Months close in order; reopening (latest closed month
            -- only) stamps the row, and closing again adds a new one.
            CREATE TABLE pallet_month_close (
                id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                warehouse_id   BIGINT NOT NULL REFERENCES warehouse(id),
                month          DATE NOT NULL CHECK (month = date_trunc('month', month)::date),  -- the 1st
                closed_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
                closed_by      BIGINT NOT NULL REFERENCES app_user(id),
                reopened_at    TIMESTAMPTZ,
                reopened_by    BIGINT REFERENCES app_user(id),
                reopen_reason  VARCHAR(255),
                CONSTRAINT ck_pallet_month_reopened CHECK (reopened_at IS NULL OR (reopened_by IS NOT NULL AND reopen_reason IS NOT NULL))
            );

            CREATE UNIQUE INDEX uq_pallet_month_closed ON pallet_month_close (warehouse_id, month) WHERE reopened_at IS NULL;

            -- Serialises every change to one scope (the service takes it before checking
            -- what is available; fn_pallet_recalc takes it again).
            CREATE OR REPLACE FUNCTION fn_pallet_lock(p_warehouse_id BIGINT, p_customer_id BIGINT, p_status VARCHAR) RETURNS VOID AS $$
            BEGIN
                PERFORM pg_advisory_xact_lock(hashtextextended('pallet:' || p_warehouse_id || ':' || p_customer_id || ':' || p_status, 0));
            END;
            $$ LANGUAGE plpgsql;

            -- Rebuilds pallet_day for one scope from p_from on, from the movements.
            -- Raises "Pallet balance negative" if any day would end below 0.
            CREATE OR REPLACE FUNCTION fn_pallet_recalc(p_warehouse_id BIGINT, p_customer_id BIGINT, p_status VARCHAR, p_from DATE) RETURNS VOID AS $$
            DECLARE
                v_prev   INTEGER;
                v_open   INTEGER;
                v_close  INTEGER;
                r        RECORD;
            BEGIN
                PERFORM fn_pallet_lock(p_warehouse_id, p_customer_id, p_status);

                DELETE FROM pallet_day
                 WHERE warehouse_id = p_warehouse_id AND customer_id = p_customer_id
                   AND storage_status = p_status AND day >= p_from;

                SELECT closing INTO v_prev FROM pallet_day
                 WHERE warehouse_id = p_warehouse_id AND customer_id = p_customer_id
                   AND storage_status = p_status AND day < p_from
                 ORDER BY day DESC LIMIT 1;
                v_prev := COALESCE(v_prev, 0);

                FOR r IN
                    SELECT m.movement_date AS day,
                           SUM(m.pallets) FILTER (WHERE t.is_opening) AS opened,
                           SUM(m.pallets) FILTER (WHERE t.direction = 'IN' AND NOT t.is_opening AND NOT t.is_adjustment) AS p_in,
                           SUM(m.pallets) FILTER (WHERE t.direction = 'OUT' AND NOT t.is_adjustment) AS p_out,
                           SUM(CASE WHEN t.direction = 'IN' THEN m.pallets ELSE -m.pallets END) FILTER (WHERE t.is_adjustment) AS adjusted,
                           SUM(m.loose_boxes) FILTER (WHERE t.direction = 'IN' AND NOT t.is_opening AND NOT t.is_adjustment) AS boxes_in,
                           SUM(m.loose_boxes) FILTER (WHERE t.direction = 'OUT' AND NOT t.is_adjustment) AS boxes_out,
                           SUM(m.pieces) FILTER (WHERE t.direction = 'IN' AND NOT t.is_opening AND NOT t.is_adjustment) AS pieces_in,
                           SUM(m.pieces) FILTER (WHERE t.direction = 'OUT' AND NOT t.is_adjustment) AS pieces_out,
                           SUM(m.cbm) FILTER (WHERE t.direction = 'IN' AND NOT t.is_opening AND NOT t.is_adjustment) AS cbm_in,
                           SUM(m.cbm) FILTER (WHERE t.direction = 'OUT' AND NOT t.is_adjustment) AS cbm_out,
                           SUM(m.pallets_wrapped) AS wrapped,
                           SUM(m.handled_pallets) AS handled,
                           SUM(m.overtime) AS overtime,
                           COUNT(*) AS entries
                      FROM pallet_movement m
                      JOIN pallet_movement_type t ON t.code = m.movement_type
                     WHERE m.warehouse_id = p_warehouse_id AND m.customer_id = p_customer_id
                       AND m.storage_status = p_status AND m.movement_date >= p_from
                       AND m.deleted_at IS NULL
                     GROUP BY m.movement_date
                     ORDER BY m.movement_date
                LOOP
                    v_open := v_prev + COALESCE(r.opened, 0);
                    v_close := v_open + COALESCE(r.p_in, 0) - COALESCE(r.p_out, 0) + COALESCE(r.adjusted, 0);

                    IF v_close < 0 THEN
                        RAISE EXCEPTION 'Pallet balance negative: warehouse=%, customer=%, status=%, day=%, closing=%',
                            p_warehouse_id, p_customer_id, p_status, r.day, v_close;
                    END IF;

                    INSERT INTO pallet_day (warehouse_id, customer_id, storage_status, day, opening, pallets_in, pallets_out,
                                            adjusted, closing, boxes_in, boxes_out, pieces_in, pieces_out, cbm_in, cbm_out,
                                            wrapped, handled, overtime, entries)
                    VALUES (p_warehouse_id, p_customer_id, p_status, r.day, v_open, COALESCE(r.p_in, 0), COALESCE(r.p_out, 0),
                            COALESCE(r.adjusted, 0), v_close, COALESCE(r.boxes_in, 0), COALESCE(r.boxes_out, 0),
                            COALESCE(r.pieces_in, 0), COALESCE(r.pieces_out, 0), COALESCE(r.cbm_in, 0), COALESCE(r.cbm_out, 0),
                            r.wrapped, r.handled, r.overtime, r.entries);

                    v_prev := v_close;
                END LOOP;
            END;
            $$ LANGUAGE plpgsql;

            -- What a movement must be (the database's safety net; PalletLedgerService
            -- checks the same first, with translated messages). Fills other_warehouse_id.
            CREATE OR REPLACE FUNCTION fn_validate_pallet_movement() RETURNS TRIGGER AS $$
            DECLARE
                v_type     pallet_movement_type%ROWTYPE;
                v_doc      RECORD;
                v_side     BIGINT;
                v_dest     BOOLEAN;
                v_opening  DATE;
            BEGIN
                SELECT * INTO v_type FROM pallet_movement_type WHERE code = NEW.movement_type;

                -- Deleting: only an Opening is checked (nothing may stand on it).
                IF NEW.deleted_at IS NOT NULL THEN
                    IF v_type.is_opening AND EXISTS (
                        SELECT 1 FROM pallet_movement
                         WHERE warehouse_id = NEW.warehouse_id AND customer_id = NEW.customer_id
                           AND storage_status = NEW.storage_status AND id <> NEW.id AND deleted_at IS NULL) THEN
                        RAISE EXCEPTION 'Pallet opening in use: movement=%', NEW.id;
                    END IF;
                    RETURN NEW;
                END IF;

                IF v_type.is_opening THEN
                    IF NEW.transaction_id IS NOT NULL OR NEW.external_doc_no IS NOT NULL OR NEW.loose_boxes > 0
                       OR NEW.pieces > 0 OR NEW.cbm IS NOT NULL OR NEW.pallets_wrapped > 0 OR NEW.handled_pallets > 0 OR NEW.overtime > 0 THEN
                        RAISE EXCEPTION 'Pallet opening invalid: an opening has only pallets';
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM pallet_movement
                         WHERE warehouse_id = NEW.warehouse_id AND customer_id = NEW.customer_id
                           AND storage_status = NEW.storage_status AND id IS DISTINCT FROM NEW.id
                           AND deleted_at IS NULL AND movement_date < NEW.movement_date) THEN
                        RAISE EXCEPTION 'Pallet opening too late: warehouse=%, customer=%, status=%, date=%',
                            NEW.warehouse_id, NEW.customer_id, NEW.storage_status, NEW.movement_date;
                    END IF;
                    NEW.other_warehouse_id := NULL;
                    RETURN NEW;
                END IF;

                -- Rule 1: pallets or loose boxes.
                IF NEW.pallets = 0 AND NEW.loose_boxes = 0 THEN
                    RAISE EXCEPTION 'Pallet movement empty: pallets or loose boxes required';
                END IF;

                -- Every other movement comes after the scope's Opening.
                SELECT movement_date INTO v_opening FROM pallet_movement m
                  JOIN pallet_movement_type t ON t.code = m.movement_type AND t.is_opening
                 WHERE m.warehouse_id = NEW.warehouse_id AND m.customer_id = NEW.customer_id
                   AND m.storage_status = NEW.storage_status AND m.deleted_at IS NULL;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Pallet opening missing: warehouse=%, customer=%, status=%',
                        NEW.warehouse_id, NEW.customer_id, NEW.storage_status;
                END IF;
                IF NEW.movement_date < v_opening THEN
                    RAISE EXCEPTION 'Pallet before opening: date=%, opening=%', NEW.movement_date, v_opening;
                END IF;

                IF v_type.is_adjustment THEN
                    IF NEW.transaction_id IS NOT NULL OR NEW.external_doc_no IS NOT NULL OR NEW.reason_code IS NULL OR NEW.counted_pallets IS NULL THEN
                        RAISE EXCEPTION 'Pallet adjustment invalid: a count and a reason, no operation';
                    END IF;
                    NEW.other_warehouse_id := NULL;
                    RETURN NEW;
                END IF;

                IF NEW.transaction_id IS NULL THEN
                    IF NEW.source = 'IMPORT' AND NEW.external_doc_no IS NOT NULL THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'Pallet document required: movement type %', NEW.movement_type;
                END IF;

                SELECT transaction_type, customer_id, warehouse_id, to_warehouse_id, status INTO v_doc
                  FROM stock_transaction WHERE id = NEW.transaction_id;

                -- A Transfer In is entered where the transfer arrives (its To warehouse);
                -- everything else where it leaves / is received.
                SELECT requires_destination_warehouse INTO v_dest FROM transaction_type WHERE code = v_type.document_type;
                v_side := CASE WHEN v_dest AND v_type.direction = 'IN' THEN v_doc.to_warehouse_id ELSE v_doc.warehouse_id END;

                IF v_doc.transaction_type IS DISTINCT FROM v_type.document_type
                   OR v_doc.customer_id <> NEW.customer_id
                   OR v_side IS DISTINCT FROM NEW.warehouse_id
                   OR NOT (v_doc.status = ANY (v_type.document_statuses)) THEN
                    RAISE EXCEPTION 'Pallet document invalid: transaction=%, movement type=%', NEW.transaction_id, NEW.movement_type;
                END IF;

                NEW.other_warehouse_id := CASE
                    WHEN NOT v_dest THEN NULL
                    WHEN v_type.direction = 'IN' THEN v_doc.warehouse_id
                    ELSE v_doc.to_warehouse_id END;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_validate_pallet_movement
                BEFORE INSERT OR UPDATE ON pallet_movement
                FOR EACH ROW EXECUTE FUNCTION fn_validate_pallet_movement();

            -- The lock a month close takes on a warehouse (exclusive), and every change
            -- to its movements (shared): a movement saved while a month is being closed
            -- waits, then sees the close.
            CREATE OR REPLACE FUNCTION fn_pallet_month_lock(p_warehouse_id BIGINT, p_exclusive BOOLEAN) RETURNS VOID AS $$
            BEGIN
                IF p_exclusive THEN
                    PERFORM pg_advisory_xact_lock(hashtextextended('pallet-month:' || p_warehouse_id, 0));
                ELSE
                    PERFORM pg_advisory_xact_lock_shared(hashtextextended('pallet-month:' || p_warehouse_id, 0));
                END IF;
            END;
            $$ LANGUAGE plpgsql;

            -- A closed month's movements can't be added, changed or deleted (old and new date).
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
                       AND month = date_trunc('month', OLD.movement_date)::date) THEN
                    RAISE EXCEPTION 'Pallet month closed: warehouse=%, month=%', OLD.warehouse_id, date_trunc('month', OLD.movement_date)::date;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') AND EXISTS (
                    SELECT 1 FROM pallet_month_close
                     WHERE warehouse_id = NEW.warehouse_id AND reopened_at IS NULL
                       AND month = date_trunc('month', NEW.movement_date)::date) THEN
                    RAISE EXCEPTION 'Pallet month closed: warehouse=%, month=%', NEW.warehouse_id, date_trunc('month', NEW.movement_date)::date;
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_pallet_period_lock
                BEFORE INSERT OR UPDATE OR DELETE ON pallet_movement
                FOR EACH ROW EXECUTE FUNCTION fn_pallet_period_lock();

            INSERT INTO pallet_movement_type (code, direction, document_type, document_statuses, is_opening, is_adjustment, display_order) VALUES
                ('OPENING',        'IN',  NULL,       NULL,                                    TRUE,  FALSE, 1),
                ('RECEIPT',        'IN',  'IN',       ARRAY['POSTED'],                         FALSE, FALSE, 2),
                ('TRANSFER_IN',    'IN',  'TRANSFER', ARRAY['DISPATCHED', 'RECEIVED', 'POSTED'], FALSE, FALSE, 3),
                ('DELIVERY',       'OUT', 'OUT',      ARRAY['DISPATCHED', 'POSTED'],           FALSE, FALSE, 4),
                ('TRANSFER_OUT',   'OUT', 'TRANSFER', ARRAY['DISPATCHED', 'RECEIVED', 'POSTED'], FALSE, FALSE, 5),
                ('ADJUSTMENT_IN',  'IN',  NULL,       NULL,                                    FALSE, TRUE,  6),
                ('ADJUSTMENT_OUT', 'OUT', NULL,       NULL,                                    FALSE, TRUE,  7);

            ALTER TABLE pallet_movement_type ENABLE ROW LEVEL SECURITY;
            ALTER TABLE pallet_movement ENABLE ROW LEVEL SECURITY;
            ALTER TABLE pallet_day ENABLE ROW LEVEL SECURITY;
            ALTER TABLE pallet_month_close ENABLE ROW LEVEL SECURITY;
            SQL);

        foreach (self::PERMISSIONS as $code => [$description, $roles]) {
            $id = DB::table('permission')->where('code', $code)->value('id')
                ?? DB::table('permission')->insertGetId(['code' => $code, 'description' => $description, 'module' => 'PALLET'], 'id');

            $roleIds = DB::table('role')->whereIn('code', ['ADMIN', ...$roles])->pluck('id');
            DB::table('role_permission')->insertOrIgnore($roleIds->map(fn ($roleId) => ['role_id' => $roleId, 'permission_id' => $id])->values()->all());
        }

        Permissions::flush();
    }

    public function down(): void
    {
        $permissions = DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->select('id');
        DB::table('role_permission')->whereIn('permission_id', $permissions)->delete();
        DB::table('permission')->whereIn('code', array_keys(self::PERMISSIONS))->delete();
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS pallet_month_close;
            DROP TABLE IF EXISTS pallet_day;
            DROP TABLE IF EXISTS pallet_movement;
            DROP TABLE IF EXISTS pallet_movement_type;
            DROP FUNCTION IF EXISTS fn_pallet_period_lock();
            DROP FUNCTION IF EXISTS fn_pallet_month_lock(BIGINT, BOOLEAN);
            DROP FUNCTION IF EXISTS fn_validate_pallet_movement();
            DROP FUNCTION IF EXISTS fn_pallet_recalc(BIGINT, BIGINT, VARCHAR, DATE);
            DROP FUNCTION IF EXISTS fn_pallet_lock(BIGINT, BIGINT, VARCHAR);
            SQL);

        Permissions::flush();
    }
};
