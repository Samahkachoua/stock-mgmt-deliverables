<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Daily tracker: a movement may belong to several operations ticked
     * together (one total for three Delivery notes on one truck). The
     * operations move from pallet_movement.transaction_id to
     * pallet_movement_operation, which keeps "one movement per operation,
     * type, warehouse and storage status". Same as schema.sql.
     */
    public function up(): void
    {
        if (Schema::hasTable('pallet_movement_operation')) {
            return;
        }

        DB::unprepared(<<<'SQL'
            -- The old unique index has the new one's name: it goes first.
            DROP INDEX IF EXISTS uq_pallet_movement_doc;
            DROP INDEX IF EXISTS idx_pallet_movement_transaction;

            -- The operations a movement belongs to: one, or several ticked together (three
            -- Delivery notes on one truck: one movement, its pallets their total). They are
            -- of the movement's type, customer and warehouse side; transfers ticked together
            -- share their other warehouse. movement_type, warehouse_id, storage_status and
            -- active copy the movement (fn_validate_pallet_operation, fn_sync_pallet_operations),
            -- so an operation gets one movement per type, warehouse and storage status (a
            -- Delivery note with frozen and ambient goods: two).
            CREATE TABLE pallet_movement_operation (
                id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                movement_id     BIGINT NOT NULL REFERENCES pallet_movement(id),
                transaction_id  BIGINT NOT NULL REFERENCES stock_transaction(id),
                movement_type   VARCHAR(20) NOT NULL,
                warehouse_id    BIGINT NOT NULL,
                storage_status  VARCHAR(20) NOT NULL,
                active          BOOLEAN NOT NULL DEFAULT TRUE,    -- false once the movement is deleted
                CONSTRAINT uq_pallet_movement_operation UNIQUE (movement_id, transaction_id)
            );

            CREATE INDEX idx_pallet_operation_transaction ON pallet_movement_operation (transaction_id);
            CREATE UNIQUE INDEX uq_pallet_movement_doc ON pallet_movement_operation (transaction_id, movement_type, warehouse_id, storage_status)
                WHERE active;
            ALTER TABLE pallet_movement_operation ENABLE ROW LEVEL SECURITY;

            -- The links movements have today, as they are (no new checks on old rows).
            INSERT INTO pallet_movement_operation (movement_id, transaction_id, movement_type, warehouse_id, storage_status, active)
            SELECT id, transaction_id, movement_type, warehouse_id, storage_status, deleted_at IS NULL
              FROM pallet_movement WHERE transaction_id IS NOT NULL;

            ALTER TABLE pallet_movement DROP CONSTRAINT ck_pallet_movement_external;
            ALTER TABLE pallet_movement DROP COLUMN transaction_id;
            ALTER TABLE pallet_movement ADD CONSTRAINT ck_pallet_movement_external
                CHECK (external_doc_no IS NULL OR source = 'IMPORT');

            CREATE OR REPLACE FUNCTION fn_validate_pallet_movement() RETURNS TRIGGER AS $$
            DECLARE
                v_type     pallet_movement_type%ROWTYPE;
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
                    IF NEW.external_doc_no IS NOT NULL OR NEW.loose_boxes > 0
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
                    IF NEW.external_doc_no IS NOT NULL OR NEW.reason_code IS NULL OR NEW.counted_pallets IS NULL THEN
                        RAISE EXCEPTION 'Pallet adjustment invalid: a count and a reason, no operation';
                    END IF;
                    NEW.other_warehouse_id := NULL;
                    RETURN NEW;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            -- What a movement's operation must be: of the movement's type, customer and
            -- warehouse side (a Transfer In: its To warehouse), in a status the type allows,
            -- a transfer with the movement's other warehouse; not in a closed month. Copies
            -- the movement's type, warehouse, storage status and whether it is deleted.
            CREATE OR REPLACE FUNCTION fn_validate_pallet_operation() RETURNS TRIGGER AS $$
            DECLARE
                v_move   pallet_movement%ROWTYPE;
                v_type   pallet_movement_type%ROWTYPE;
                v_doc    RECORD;
                v_dest   BOOLEAN;
                v_side   BIGINT;
                v_other  BIGINT;
            BEGIN
                SELECT * INTO v_move FROM pallet_movement WHERE id = NEW.movement_id;
                SELECT * INTO v_type FROM pallet_movement_type WHERE code = v_move.movement_type;

                NEW.movement_type := v_move.movement_type;
                NEW.warehouse_id := v_move.warehouse_id;
                NEW.storage_status := v_move.storage_status;
                NEW.active := v_move.deleted_at IS NULL;

                IF NOT NEW.active THEN
                    RETURN NEW;
                END IF;

                IF v_type.document_type IS NULL THEN
                    RAISE EXCEPTION 'Pallet document invalid: movement type % links no operation', v_move.movement_type;
                END IF;

                IF EXISTS (SELECT 1 FROM pallet_month_close
                            WHERE warehouse_id = v_move.warehouse_id AND reopened_at IS NULL
                              AND month >= date_trunc('month', v_move.movement_date)::date) THEN
                    RAISE EXCEPTION 'Pallet month closed: warehouse=%, month=%', v_move.warehouse_id, date_trunc('month', v_move.movement_date)::date;
                END IF;

                SELECT transaction_type, customer_id, warehouse_id, to_warehouse_id, status INTO v_doc
                  FROM stock_transaction WHERE id = NEW.transaction_id;
                SELECT requires_destination_warehouse INTO v_dest FROM transaction_type WHERE code = v_type.document_type;
                v_side := CASE WHEN v_dest AND v_type.direction = 'IN' THEN v_doc.to_warehouse_id ELSE v_doc.warehouse_id END;
                v_other := CASE WHEN NOT v_dest THEN NULL WHEN v_type.direction = 'IN' THEN v_doc.warehouse_id ELSE v_doc.to_warehouse_id END;

                IF v_doc.transaction_type IS DISTINCT FROM v_type.document_type
                   OR v_doc.customer_id <> v_move.customer_id
                   OR v_side IS DISTINCT FROM v_move.warehouse_id
                   OR v_other IS DISTINCT FROM v_move.other_warehouse_id
                   OR NOT (v_doc.status = ANY (v_type.document_statuses)) THEN
                    RAISE EXCEPTION 'Pallet document invalid: transaction=%, movement type=%', NEW.transaction_id, v_move.movement_type;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_validate_pallet_operation
                BEFORE INSERT OR UPDATE ON pallet_movement_operation
                FOR EACH ROW EXECUTE FUNCTION fn_validate_pallet_operation();

            -- A movement's operations follow it: its type, warehouse and storage status,
            -- and deleting it frees them (they may be linked again).
            CREATE OR REPLACE FUNCTION fn_sync_pallet_operations() RETURNS TRIGGER AS $$
            BEGIN
                UPDATE pallet_movement_operation
                   SET movement_type = NEW.movement_type, warehouse_id = NEW.warehouse_id,
                       storage_status = NEW.storage_status, active = NEW.deleted_at IS NULL
                 WHERE movement_id = NEW.id
                   AND (movement_type, warehouse_id, storage_status, active)
                       IS DISTINCT FROM (NEW.movement_type, NEW.warehouse_id, NEW.storage_status, NEW.deleted_at IS NULL);
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_sync_pallet_operations
                AFTER UPDATE ON pallet_movement
                FOR EACH ROW EXECUTE FUNCTION fn_sync_pallet_operations();

            -- At commit (PalletLedgerService checks it at once with SET CONSTRAINTS): a
            -- movement of a linking type has at least one operation (imported history:
            -- or the old number as text), any other none.
            CREATE OR REPLACE FUNCTION fn_check_pallet_operations() RETURNS TRIGGER AS $$
            DECLARE
                v_links  BOOLEAN;
                v_row    pallet_movement%ROWTYPE;
            BEGIN
                SELECT * INTO v_row FROM pallet_movement WHERE id = NEW.id;

                IF v_row.deleted_at IS NOT NULL THEN
                    RETURN NULL;
                END IF;

                v_links := EXISTS (SELECT 1 FROM pallet_movement_operation WHERE movement_id = v_row.id AND active);

                IF (SELECT document_type IS NOT NULL FROM pallet_movement_type WHERE code = v_row.movement_type) THEN
                    IF NOT v_links AND NOT (v_row.source = 'IMPORT' AND v_row.external_doc_no IS NOT NULL) THEN
                        RAISE EXCEPTION 'Pallet document required: movement=%', v_row.id;
                    END IF;
                ELSIF v_links THEN
                    RAISE EXCEPTION 'Pallet document invalid: movement type % links no operation', v_row.movement_type;
                END IF;

                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            CREATE CONSTRAINT TRIGGER trg_check_pallet_operations
                AFTER INSERT OR UPDATE ON pallet_movement
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION fn_check_pallet_operations();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_check_pallet_operations ON pallet_movement;
            DROP TRIGGER IF EXISTS trg_sync_pallet_operations ON pallet_movement;
            DROP FUNCTION IF EXISTS fn_check_pallet_operations();
            DROP FUNCTION IF EXISTS fn_sync_pallet_operations();
            ALTER TABLE pallet_movement ADD COLUMN transaction_id BIGINT REFERENCES stock_transaction(id);
            -- Back to one operation per movement: the first one each had.
            UPDATE pallet_movement m SET transaction_id = (SELECT MIN(o.transaction_id) FROM pallet_movement_operation o WHERE o.movement_id = m.id);
            DROP TABLE pallet_movement_operation;
            DROP FUNCTION IF EXISTS fn_validate_pallet_operation();
            CREATE INDEX idx_pallet_movement_transaction ON pallet_movement (transaction_id) WHERE transaction_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_pallet_movement_doc ON pallet_movement (transaction_id, movement_type, warehouse_id, storage_status)
                WHERE transaction_id IS NOT NULL AND deleted_at IS NULL;
            SQL);
    }
};
