-- ============================================================================
-- Multi-Warehouse Stock Management System — PostgreSQL Schema
-- Logistics / 3PL domain: customer-owned stock, ledger-based movements,
-- unit-of-measure conversions, expiry dates, serials, transfers, approvals.
-- ============================================================================
-- Target: Supabase (PostgreSQL 15+), accessed by a Laravel application.
--
-- This file describes the WHOLE current database: every table (Laravel's own
-- cache / jobs / sessions tables too), column, index, function and the seed
-- data, as all migrations leave it. Only Laravel's `migrations` table is not
-- here: Laravel creates it itself before running this file. When a migration
-- changes the database, fold the change into this file as well and make that
-- migration do nothing when the change is already there (see CLAUDE.md).
--
-- How to run:
--   * From Laravel: the first migration loads this file with DB::unprepared().
--     Laravel already wraps each migration in a transaction, so this file
--     deliberately contains NO BEGIN/COMMIT (a raw COMMIT inside a Laravel
--     migration breaks its transaction handling).
--   * Standalone:   psql -1 -v ON_ERROR_STOP=1 -f schema.sql
--     (-1 runs the whole file as a single transaction).
--
-- No extensions are required: gen_random_uuid() is built into PostgreSQL 13+,
-- and emails use VARCHAR + a unique index on lower(email) instead of CITEXT
-- (Supabase installs extensions into the "extensions" schema, which Laravel's
-- default search_path of "public" does not include).
-- ============================================================================

-- ----------------------------------------------------------------------------
-- ENUM TYPES
-- ----------------------------------------------------------------------------
-- transaction_type and transaction_status used to be ENUMs here. They are now
-- proper reference tables (see "TRANSACTION TYPE & STATUS (lookup tables)"
-- below, defined before stock_transaction) so that:
--   - new types/statuses can be added with an INSERT instead of ALTER TYPE
--     (ALTER TYPE ... ADD VALUE cannot run inside a transaction in older PG
--      versions and cannot be dropped at all),
--   - each type/status can carry its own metadata (workflow flags, display
--     order, translations) instead of being a bare code, and
--   - the application can list valid types/statuses via a normal SELECT.

CREATE TYPE movement_direction AS ENUM ('IN', 'OUT');

CREATE TYPE approval_scope AS ENUM ('GLOBAL', 'CUSTOMER', 'PRODUCT');

CREATE TYPE approval_decision AS ENUM ('APPROVED', 'REJECTED');

CREATE TYPE serial_status AS ENUM ('IN_STOCK', 'ISSUED', 'DAMAGED', 'IN_TRANSIT');

CREATE TYPE adjustment_reason AS ENUM (
    'STOCK_COUNT_VARIANCE', 'LOSS_THEFT', 'DATA_ENTRY_CORRECTION', 'OTHER'
);

CREATE TYPE damage_reason AS ENUM (
    'HANDLING', 'TRANSPORT', 'EXPIRED', 'WAREHOUSE_INCIDENT', 'OTHER'
);

-- ----------------------------------------------------------------------------
-- USERS, ROLES, PERMISSIONS
-- ----------------------------------------------------------------------------

CREATE TABLE app_user (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email           VARCHAR(255) NOT NULL,   -- unique case-insensitively, see uq_app_user_email
    full_name       VARCHAR(150) NOT NULL,
    password_hash   TEXT NOT NULL,           -- Laravel model: protected $authPasswordName = 'password_hash';
    remember_token  VARCHAR(100),            -- required by Laravel's "remember me"
    -- Set for the customer's own staff (a "customer user"): they only ever see
    -- that customer's data (CustomerScope). NULL for the warehouse company's
    -- staff. FK added after the customer table.
    customer_id     BIGINT NULL,
    -- The warehouse pages start on (forms, lists, reports); one of the user's
    -- user_warehouse rows. NULL = their first warehouse. FK added after the warehouse table.
    default_warehouse_id BIGINT NULL,
    preferred_lang  VARCHAR(5) NOT NULL DEFAULT 'en', -- en | ar | fr
    preferred_theme VARCHAR(10) NOT NULL DEFAULT 'system'
                    CHECK (preferred_theme IN ('light', 'dark', 'system')),
    -- Email when an order in their warehouses is added, changed or cancelled (only with the orders'
    -- confirm permission); Settings › Users "Email about orders".
    notify_new_orders BOOLEAN NOT NULL DEFAULT TRUE,
    -- The same for draft receipts (only with their confirm permission); "Email about draft receipts".
    notify_draft_receipts BOOLEAN NOT NULL DEFAULT TRUE,
    -- Email when an Adjustment / Damage in their warehouses waits for their approval (only with
    -- the type's approve permission); Settings › Users "Email about approval requests".
    notify_approvals BOOLEAN NOT NULL DEFAULT TRUE,
    -- Email when their own Adjustment / Damage is approved or rejected; "Email about my approval results".
    notify_approval_results BOOLEAN NOT NULL DEFAULT TRUE,
    -- Set when an administrator types the password (Settings › Users): the user must
    -- choose their own at the next sign-in. Cleared by Change password or a reset.
    must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
    active          BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX uq_app_user_email ON app_user (lower(email));

CREATE TABLE role (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code        VARCHAR(50) NOT NULL,   -- ADMIN, MANAGER, OPERATOR, DATA_ENTRY, AUDITOR, CUSTOMER
    name        VARCHAR(100) NOT NULL,
    is_system   BOOLEAN NOT NULL DEFAULT FALSE, -- system roles cannot be deleted
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (code, name)
);

CREATE TABLE permission (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code        VARCHAR(100) NOT NULL UNIQUE, -- e.g. stock.in.create, damage.approve, product.import
    description VARCHAR(255) NOT NULL,
    module      VARCHAR(50) NOT NULL          -- e.g. STOCK, PRODUCT, REPORT, ADMIN
);

CREATE TABLE role_permission (
    role_id       BIGINT NOT NULL REFERENCES role(id) ON DELETE CASCADE,
    permission_id BIGINT NOT NULL REFERENCES permission(id) ON DELETE CASCADE,
    PRIMARY KEY (role_id, permission_id)
);

CREATE TABLE user_role (
    user_id BIGINT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
    role_id BIGINT NOT NULL REFERENCES role(id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, role_id)
);

-- ----------------------------------------------------------------------------
-- COMPANY SETTINGS (Settings › General)
-- ----------------------------------------------------------------------------
-- One row per setting. 'timezone': the IANA time zone the whole company works
-- in (what "today" is, how stored UTC times are shown); App\Support\CompanyTime.
CREATE TABLE app_setting (
    key         VARCHAR(50) PRIMARY KEY,
    value       TEXT NOT NULL,
    updated_by  BIGINT REFERENCES app_user(id),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

INSERT INTO app_setting (key, value) VALUES ('timezone', 'Asia/Beirut');
-- Operation numbers start again at 1 every year (Settings › General, see doc_counter).
INSERT INTO app_setting (key, value) VALUES ('doc_numbers_reset_yearly', 'false');
-- 'cc_email' (Settings › General "CC email", no row = none): copied on the storage
-- emails and the "Delivered" email to a branch manager (App\Support\CcEmail).

-- ----------------------------------------------------------------------------
-- WAREHOUSES & CUSTOMERS
-- ----------------------------------------------------------------------------

CREATE TABLE warehouse (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code        VARCHAR(20) NOT NULL,
    name        VARCHAR(150) NOT NULL,
    city        VARCHAR(100) NOT NULL,   -- one warehouse = one location/city
    address     TEXT,
    -- No time zone here: every warehouse works in the company's (app_setting 'timezone').
    active      BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (code, name)
);

CREATE TABLE user_warehouse (           -- restrict which warehouses a user may post in
    user_id      BIGINT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
    warehouse_id BIGINT NOT NULL REFERENCES warehouse(id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, warehouse_id)
);

ALTER TABLE app_user
    ADD CONSTRAINT fk_user_default_warehouse FOREIGN KEY (default_warehouse_id) REFERENCES warehouse(id);

CREATE TABLE customer (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code        VARCHAR(20) NOT NULL,
    name        VARCHAR(150) NOT NULL,
    contact_email VARCHAR(255),
    contact_phone VARCHAR(50),
    active      BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (code, name)
);

ALTER TABLE app_user
    ADD CONSTRAINT fk_user_customer FOREIGN KEY (customer_id) REFERENCES customer(id);

-- A customer's branches (shops, sites). Shown on orders (and the delivery
-- notes made from them) as where the goods go to; they never affect stock.
-- Draft receipts and receipts have no branch.
CREATE TABLE customer_branch (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    customer_id BIGINT NOT NULL REFERENCES customer(id),
    code        VARCHAR(20) NOT NULL,
    -- Required in the form; NULL only on branches created before it existed.
    manager_email VARCHAR(320),
    name        VARCHAR(150) NOT NULL,
    address     TEXT,
    active      BOOLEAN NOT NULL DEFAULT TRUE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    -- The warehouse that serves the branch: an Order for it
    -- starts there (the user may switch to another of theirs). Required in the
    -- form; NULL only on branches created before it existed.
    warehouse_id BIGINT REFERENCES warehouse(id),
    UNIQUE (customer_id, code),
    UNIQUE (id, customer_id)          -- target of the (branch, customer) foreign keys below
);

CREATE INDEX ix_customer_branch_warehouse ON customer_branch (warehouse_id);

-- One branch per customer per manager email (any case).
CREATE UNIQUE INDEX uq_customer_branch_manager_email
    ON customer_branch (customer_id, lower(manager_email)) WHERE manager_email IS NOT NULL;

-- Branches a customer user works for (optional). A user with none sees every
-- branch of their customer.
CREATE TABLE user_customer_branch (
    user_id   BIGINT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
    branch_id BIGINT NOT NULL REFERENCES customer_branch(id) ON DELETE CASCADE,
    PRIMARY KEY (user_id, branch_id)
);

-- A user may only be linked to branches of their own customer.
CREATE OR REPLACE FUNCTION fn_check_user_branch() RETURNS TRIGGER AS $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM app_user u JOIN customer_branch b ON b.customer_id = u.customer_id
         WHERE u.id = NEW.user_id AND b.id = NEW.branch_id
    ) THEN
        RAISE EXCEPTION 'Branch % does not belong to the customer of user %', NEW.branch_id, NEW.user_id;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_check_user_branch
    BEFORE INSERT OR UPDATE ON user_customer_branch
    FOR EACH ROW EXECUTE FUNCTION fn_check_user_branch();

-- ----------------------------------------------------------------------------
-- UNITS OF MEASURE
-- ----------------------------------------------------------------------------

CREATE TABLE unit (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code        VARCHAR(20) NOT NULL,     -- PC, BOX, PLT, KG
    name        VARCHAR(100) NOT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (code, name)
);

-- ----------------------------------------------------------------------------
-- DRIVERS (Settings › Drivers; shared by all warehouses)
-- Not linked to delivery notes (a note has no driver; trips, later, will
-- carry one).
-- ----------------------------------------------------------------------------

CREATE TABLE driver (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    licence_no  VARCHAR(30) NOT NULL UNIQUE,
    national_id VARCHAR(30) NOT NULL UNIQUE,
    phone       VARCHAR(30) NOT NULL,
    truck_no    VARCHAR(30) NOT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ----------------------------------------------------------------------------
-- PRODUCTS (owned by a customer)
-- ----------------------------------------------------------------------------

-- How cold an item must be kept (shown on the item, in the item picker and on
-- printouts). Optional per item; the range is in degrees Celsius.
CREATE TABLE storage_status (
    code           VARCHAR(20) PRIMARY KEY,   -- AMBIENT, COOL, CHILLED, FROZEN, DEEP_FROZEN
    temp_min_c     SMALLINT NOT NULL,
    temp_max_c     SMALLINT NOT NULL,
    display_order  SMALLINT NOT NULL,
    CHECK (temp_max_c > temp_min_c)
);

-- Warehouse emails by storage status (Settings › Storage emails): per customer,
-- an address and the storage statuses it handles (["FROZEN","CHILLED"]). When an
-- Order is confirmed, each address gets the Delivery note PDF with only the lines
-- of its statuses. Email kept trimmed and lower case; one row per address.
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

CREATE TABLE product (
    id                      BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    customer_id             BIGINT NOT NULL REFERENCES customer(id),
    sku                     VARCHAR(50) NOT NULL,
    name_en                 VARCHAR(200) NOT NULL,
    name_ar                 VARCHAR(200),
    name_fr                 VARCHAR(200),
    base_unit_id            BIGINT NOT NULL REFERENCES unit(id),
    track_expiry            BOOLEAN NOT NULL DEFAULT FALSE,
    track_serial            BOOLEAN NOT NULL DEFAULT FALSE,
    -- A service (packing, delivery fee...) is a line on receipts and delivery
    -- notes but never stock: no movement, balance, expiry or serial.
    is_service              BOOLEAN NOT NULL DEFAULT FALSE,
    storage_status          VARCHAR(20) REFERENCES storage_status(code),  -- NULL = not set
    approval_threshold_qty  NUMERIC(18,4),        -- product-level override; NULL = fall back to customer/global
    active                  BOOLEAN NOT NULL DEFAULT TRUE,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (customer_id, sku),
    CONSTRAINT ck_product_service_untracked
        CHECK (NOT is_service OR (NOT track_expiry AND NOT track_serial))
    -- Rule "a serial-tracked product (or a service) may only use its base unit"
    -- is enforced by the trg_validate_product_unit trigger on product_unit below.
);

-- Alternate units + conversion factor to base unit. The base unit is always the
-- SMALLEST unit a product is stocked in (e.g. Piece, not Box): factor_to_base
-- for the base unit's own row is always 1, and every alternate (larger) unit
-- must convert to MORE than 1 base unit (e.g. 1 Box = 12 Piece). This is
-- enforced by trg_validate_product_unit below, not just by convention.
CREATE TABLE product_unit (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id      BIGINT NOT NULL REFERENCES product(id) ON DELETE CASCADE,
    unit_id         BIGINT NOT NULL REFERENCES unit(id),
    factor_to_base  NUMERIC(18,6) NOT NULL CHECK (factor_to_base >= 1), -- 1 of this unit = factor_to_base base units
    is_default      BOOLEAN NOT NULL DEFAULT FALSE,  -- exactly one row (the base unit itself) should be default
    UNIQUE (product_id, unit_id)
);

CREATE TABLE product_barcode (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id  BIGINT NOT NULL REFERENCES product(id) ON DELETE CASCADE,
    unit_id     BIGINT REFERENCES unit(id),            -- NULL = barcode applies at base-unit level
    barcode     VARCHAR(100) NOT NULL,
    UNIQUE (barcode)
);

-- Enforces two rules on every product_unit row:
--   1. Serial-tracked products and services may only have their base unit (no alt units).
--   2. The base unit is always the smallest unit: the base unit's own row (if
--      present) must have factor_to_base = 1, and every alternate (non-base)
--      unit must have factor_to_base > 1 (it must represent MORE than one
--      base unit — e.g. 1 Box = 12 Piece, never 1 Box = 1 Piece or 0.5 Piece).
CREATE OR REPLACE FUNCTION fn_validate_product_unit() RETURNS TRIGGER AS $$
DECLARE
    v_track_serial BOOLEAN;
    v_is_service   BOOLEAN;
    v_base_unit_id BIGINT;
BEGIN
    SELECT track_serial, is_service, base_unit_id INTO v_track_serial, v_is_service, v_base_unit_id
    FROM product WHERE id = NEW.product_id;

    IF v_track_serial AND NEW.unit_id <> v_base_unit_id THEN
        RAISE EXCEPTION 'Serial-tracked products only support their base unit (product_id=%)', NEW.product_id;
    END IF;

    IF v_is_service AND NEW.unit_id <> v_base_unit_id THEN
        RAISE EXCEPTION 'Services only support their base unit (product_id=%)', NEW.product_id;
    END IF;

    IF NEW.unit_id = v_base_unit_id THEN
        IF NEW.factor_to_base <> 1 THEN
            RAISE EXCEPTION 'The base unit''s own conversion factor must be 1 (product_id=%, given %)', NEW.product_id, NEW.factor_to_base;
        END IF;
    ELSE
        IF NEW.factor_to_base <= 1 THEN
            RAISE EXCEPTION 'Alternate unit must convert to more than 1 base unit — the base unit is defined as the smallest unit (product_id=%, unit_id=%, given factor=%)',
                NEW.product_id, NEW.unit_id, NEW.factor_to_base;
        END IF;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_validate_product_unit
    BEFORE INSERT OR UPDATE ON product_unit
    FOR EACH ROW EXECUTE FUNCTION fn_validate_product_unit();

-- ----------------------------------------------------------------------------
-- EXPIRY (for expiry-tracked products)
-- ----------------------------------------------------------------------------
-- Stock of an expiry-tracked product is kept per expiry date AND batch number.
-- Lines, movements, balances and in-transit rows carry expiry_date and batch_no
-- themselves (both NULL for products that don't track expiry; batch_no NULL =
-- "no batch", stock from before batches existed).
--
-- product_batch: one row per item and batch number, with its one expiry date
-- (a batch never has two dates). Lines and movements reference it through
-- (product_id, batch_no, expiry_date); a NULL batch_no skips the reference.
CREATE TABLE product_batch (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id  BIGINT NOT NULL REFERENCES product(id),
    batch_no    VARCHAR(40) NOT NULL CHECK (batch_no <> '' AND batch_no = upper(btrim(batch_no))),
    expiry_date DATE NOT NULL,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT uq_product_batch UNIQUE (product_id, batch_no),
    CONSTRAINT uq_product_batch_expiry UNIQUE (product_id, batch_no, expiry_date)
);

-- Only items that track expiry have batches.
CREATE OR REPLACE FUNCTION fn_validate_product_batch() RETURNS TRIGGER AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM product WHERE id = NEW.product_id AND track_expiry) THEN
        RAISE EXCEPTION 'Only expiry-tracked products have batches (product_id=%)', NEW.product_id;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_validate_product_batch
    BEFORE INSERT OR UPDATE ON product_batch
    FOR EACH ROW EXECUTE FUNCTION fn_validate_product_batch();

-- ----------------------------------------------------------------------------
-- SERIAL NUMBERS (for serial-tracked products)
-- ----------------------------------------------------------------------------

CREATE TABLE serial_number (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id   BIGINT NOT NULL REFERENCES product(id),
    serial_no    VARCHAR(150) NOT NULL,
    warehouse_id BIGINT REFERENCES warehouse(id),   -- current location; NULL if not yet received
    status       serial_status NOT NULL DEFAULT 'IN_STOCK',
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (product_id, serial_no)
);

-- ----------------------------------------------------------------------------
-- TRANSACTION TYPE & STATUS (lookup tables, replacing what used to be ENUMs)
-- ----------------------------------------------------------------------------

CREATE TABLE transaction_type (
    code                            VARCHAR(30) PRIMARY KEY,  -- OPENING_BALANCE, IN, OUT, TRANSFER, DAMAGE, ADJUSTMENT
    name                            VARCHAR(100) NOT NULL,
    requires_destination_warehouse  BOOLEAN NOT NULL DEFAULT FALSE,  -- true only for TRANSFER
    requires_dispatch_receive       BOOLEAN NOT NULL DEFAULT FALSE,  -- true only for TRANSFER
    supports_approval_threshold     BOOLEAN NOT NULL DEFAULT FALSE,  -- true for DAMAGE, ADJUSTMENT
    display_order                   SMALLINT NOT NULL DEFAULT 0,
    active                          BOOLEAN NOT NULL DEFAULT TRUE,
    -- What a type does to stock, as data (CLAUDE.md rule 4: no switch over type codes in PHP).
    --   posting_direction: IN = adds stock, OUT = takes it; NULL = decided per line
    --                      (Adjustment) or in two steps (Transfer).
    --   uses_expired:      may take expired stock (Damage writes it off);
    --                      otherwise expired stock is skipped.
    posting_direction               movement_direction,
    uses_expired                    BOOLEAN NOT NULL DEFAULT FALSE,
    --   delivery_steps:    true only for OUT (Delivery note): created CONFIRMED from
    --                      an Order (stock stays reserved), then DISPATCHED, then
    --                      POSTED when delivered (stock leaves then).
    delivery_steps                  BOOLEAN NOT NULL DEFAULT FALSE
);

CREATE TABLE transaction_status (
    code           VARCHAR(30) PRIMARY KEY,  -- DRAFT, PENDING_APPROVAL, APPROVED, REJECTED, DISPATCHED, RECEIVED, POSTED, CANCELLED, CONFIRMED
    name           VARCHAR(100) NOT NULL,
    is_terminal    BOOLEAN NOT NULL DEFAULT FALSE,  -- POSTED, REJECTED, CANCELLED
    affects_stock  BOOLEAN NOT NULL DEFAULT FALSE,  -- true only for POSTED (and DISPATCHED, via in-transit)
    display_order  SMALLINT NOT NULL DEFAULT 0,
    UNIQUE (name)
);

-- ----------------------------------------------------------------------------
-- APPROVAL THRESHOLDS (lookup order: PRODUCT -> CUSTOMER -> GLOBAL)
-- ----------------------------------------------------------------------------

CREATE TABLE approval_threshold (
    id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    scope            approval_scope NOT NULL,
    scope_id         BIGINT NULL,              -- customer_id or product_id; NULL when scope = GLOBAL
    transaction_type VARCHAR(30) NOT NULL REFERENCES transaction_type(code), -- DAMAGE or ADJUSTMENT typically
    qty_base         NUMERIC(18,4) NOT NULL CHECK (qty_base >= 0),
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (scope, scope_id, transaction_type)
);

-- ----------------------------------------------------------------------------
-- STOCK TRANSACTIONS (header) + MOVEMENTS (immutable ledger lines) + BALANCES (cache)
-- ----------------------------------------------------------------------------

CREATE TABLE stock_transaction (
    id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    doc_no           VARCHAR(50) NOT NULL UNIQUE,      -- human-readable reference, e.g. TRF-ACME-2026-000123 (see doc_counter)
    old_doc_no       VARCHAR(50) UNIQUE,               -- the number before `operations:renumber` (old links and searches)
    transaction_type VARCHAR(30) NOT NULL REFERENCES transaction_type(code),
    status           VARCHAR(30) NOT NULL DEFAULT 'DRAFT' REFERENCES transaction_status(code),
    warehouse_id     BIGINT NOT NULL REFERENCES warehouse(id),      -- source warehouse
    to_warehouse_id  BIGINT REFERENCES warehouse(id),               -- destination, TRANSFER only
    customer_id      BIGINT REFERENCES customer(id),                -- NULL only allowed for cross-customer docs (not expected)
    reason_code      VARCHAR(30),        -- damage_reason / adjustment_reason as text, validated in app layer
    reference_note   TEXT,
    -- The date the user gives the document (defaults to today; an Opening
    -- Balance may be dated back). created_at / posted_at are when it was recorded.
    document_date    DATE NOT NULL DEFAULT CURRENT_DATE,
    -- Submission token of the form that created it (a UUID made when the form
    -- opens): the same form submitted twice creates one document. NULL for
    -- documents not created from a form (imports).
    client_request_id UUID,
    -- Documents created by confirming a draft: the draft, and for a delivery
    -- note the Order's branch (information only; receipts have none). FK to stock_draft added after that table.
    customer_branch_id BIGINT REFERENCES customer_branch(id),
    draft_id         BIGINT,
    created_by       BIGINT NOT NULL REFERENCES app_user(id),
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    dispatched_at    TIMESTAMPTZ,
    dispatched_by    BIGINT REFERENCES app_user(id),
    received_at      TIMESTAMPTZ,
    received_by      BIGINT REFERENCES app_user(id),
    -- Delivery notes: when it was delivered (its stock leaves on that day).
    delivered_at     TIMESTAMPTZ,
    delivered_by     BIGINT REFERENCES app_user(id),
    posted_at        TIMESTAMPTZ,
    updated_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT chk_transfer_has_destination
        CHECK (transaction_type <> 'TRANSFER' OR to_warehouse_id IS NOT NULL),
    CONSTRAINT chk_transfer_diff_warehouse
        CHECK (transaction_type <> 'TRANSFER' OR to_warehouse_id <> warehouse_id),
    CONSTRAINT uq_stock_transaction_client_request UNIQUE (client_request_id)
);

CREATE INDEX idx_stock_transaction_wh_status ON stock_transaction (warehouse_id, status);
CREATE INDEX idx_stock_transaction_type_status ON stock_transaction (transaction_type, status);
CREATE INDEX idx_stock_transaction_list ON stock_transaction (warehouse_id, transaction_type, document_date DESC);

-- Reference numbers (doc_no): one counter per customer, DN-ACME-2026-000045
-- (prefix, customer code, year, number). scope = type code (IN, OUT, ...) or
-- DRAFT_IN / DRAFT_OUT. App\Services\Stock\DocumentNumbers takes the next one
-- with INSERT ... ON CONFLICT DO UPDATE ... RETURNING inside the save
-- transaction: the row stays locked until commit, so two saves never get the
-- same number, and a rolled-back save gives its number back (no gaps).
-- app_setting 'doc_numbers_reset_yearly': 'true' starts every year at 1;
-- 'false' (default) continues from the previous year's last number.
CREATE TABLE doc_counter (
    scope        VARCHAR(30) NOT NULL,
    customer_id  BIGINT NOT NULL REFERENCES customer(id) ON DELETE CASCADE,
    year         INT NOT NULL,
    last_no      BIGINT NOT NULL CHECK (last_no > 0),
    PRIMARY KEY (scope, customer_id, year)
);

-- The numbering before doc_counter: one sequence per transaction type
-- (DN-2026-000123). Only the 2026_10_29 migration still uses them. They
-- belong to no table, so `migrate:fresh` leaves them behind: drop them first.
DROP SEQUENCE IF EXISTS doc_no_opening_balance_seq, doc_no_in_seq, doc_no_out_seq,
    doc_no_transfer_seq, doc_no_adjustment_seq, doc_no_damage_seq,
    doc_no_draft_in_seq, doc_no_draft_out_seq;
CREATE SEQUENCE doc_no_opening_balance_seq AS BIGINT START 1;
CREATE SEQUENCE doc_no_in_seq AS BIGINT START 1;
CREATE SEQUENCE doc_no_out_seq AS BIGINT START 1;
CREATE SEQUENCE doc_no_transfer_seq AS BIGINT START 1;
CREATE SEQUENCE doc_no_adjustment_seq AS BIGINT START 1;
CREATE SEQUENCE doc_no_damage_seq AS BIGINT START 1;
-- Draft receipts (DRR-) and orders (ORD-; DRI- before the rename), see stock_draft.
CREATE SEQUENCE doc_no_draft_in_seq AS BIGINT START 1;
CREATE SEQUENCE doc_no_draft_out_seq AS BIGINT START 1;

CREATE TABLE stock_transaction_line (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    transaction_id     BIGINT NOT NULL REFERENCES stock_transaction(id) ON DELETE CASCADE,
    line_no         INT NOT NULL,
    product_id      BIGINT NOT NULL REFERENCES product(id),
    expiry_date     DATE,               -- expiry-tracked products: received, or chosen when going out
    batch_no        VARCHAR(40),        -- expiry-tracked products: the batch of that expiry date
    unit_id         BIGINT NOT NULL REFERENCES unit(id),
    qty_entered     NUMERIC(18,4) NOT NULL CHECK (qty_entered > 0),
    qty_base        NUMERIC(18,4) NOT NULL CHECK (qty_base > 0),  -- computed: qty_entered * factor_to_base
    -- TRANSFER: actual qty received (may be < qty_base -> short receipt).
    -- OUT (delivery note): qty delivered to the customer (NULL until delivered;
    -- qty_base is what the Order asked for). Base units.
    qty_received    NUMERIC(18,4),
    -- Why the line arrived / was delivered short (required when qty_received < qty_base).
    -- Transfer codes are labelled in lang/<locale>/transfers.php, delivery codes
    -- (NOT_AVAILABLE, REFUSED, DAMAGED, REPLACED) in lang/<locale>/deliveries.php.
    shortage_reason VARCHAR(30),
    -- OUT only: a line delivered instead of another one (that line is REPLACED).
    replaces_line_id BIGINT REFERENCES stock_transaction_line(id),
    -- ADJUSTMENT only (user enters what they physically counted):
    --   qty_system  = balance in base units at the moment of saving
    --   qty_counted = counted quantity in base units (may be 0)
    --   direction   = IN if counted > system, OUT if counted < system
    --   qty_entered / qty_base hold the absolute difference (lines with no
    --   difference are not saved).
    qty_system      NUMERIC(18,4),
    qty_counted     NUMERIC(18,4) CHECK (qty_counted >= 0),
    direction       movement_direction,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (transaction_id, line_no),
    CONSTRAINT chk_adjustment_line_complete
        CHECK ((qty_counted IS NULL AND qty_system IS NULL AND direction IS NULL)
            OR (qty_counted IS NOT NULL AND qty_system IS NOT NULL AND direction IS NOT NULL
                AND qty_base = abs(qty_counted - qty_system))),
    CONSTRAINT chk_shortage_reason
        CHECK (shortage_reason IS NULL OR shortage_reason IN (
            'DAMAGED_IN_TRANSIT', 'MISSING', 'COUNTING_ERROR',
            'NOT_AVAILABLE', 'REFUSED', 'DAMAGED', 'REPLACED')),
    CONSTRAINT fk_transaction_line_batch FOREIGN KEY (product_id, batch_no, expiry_date)
        REFERENCES product_batch (product_id, batch_no, expiry_date)
);

-- No duplicate lines (CLAUDE.md rule 12): one line per item + unit + expiry date
-- + batch in a document, "no expiry" / "no batch" as one value each. The app
-- refuses them first, with a message.
CREATE UNIQUE INDEX uq_transaction_line_key
    ON stock_transaction_line (transaction_id, product_id, unit_id, COALESCE(expiry_date, DATE '0001-01-01'), COALESCE(batch_no, ''));

CREATE TABLE stock_transaction_line_serial (   -- serials attached to a transaction line
    line_id         BIGINT NOT NULL REFERENCES stock_transaction_line(id) ON DELETE CASCADE,
    serial_id       BIGINT NOT NULL REFERENCES serial_number(id),
    PRIMARY KEY (line_id, serial_id)
);

-- ----------------------------------------------------------------------------
-- DRAFTS (draft receipt / order)
-- ----------------------------------------------------------------------------
-- A draft never moves stock. An Order reserves it (stock_reservation): saved,
-- edited or cancelled, its reservation follows. It is for one warehouse (in the
-- header, like a receipt / delivery note); it can be edited until it is
-- confirmed. Confirming (App\Services\Stock\PostingService::confirmDraft)
-- creates one document of transaction_type in that warehouse, pointing back
-- here (stock_transaction.draft_id): a posted receipt, or a CONFIRMED delivery
-- note that takes over the Order's reservation.
--   status: DRAFT -> POSTED (shown as "Confirmed") or CANCELLED.
CREATE TABLE stock_draft (
    id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    doc_no             VARCHAR(50) NOT NULL UNIQUE,      -- e.g. DRR-ACME-2026-000004
    old_doc_no         VARCHAR(50) UNIQUE,               -- the number before `operations:renumber`
    transaction_type   VARCHAR(30) NOT NULL REFERENCES transaction_type(code), -- what confirming creates (IN / OUT)
    status             VARCHAR(30) NOT NULL DEFAULT 'DRAFT' REFERENCES transaction_status(code),
    customer_id        BIGINT NOT NULL REFERENCES customer(id),
    -- Orders only: the branch the goods go to (draft receipts have none;
    -- ones saved before that rule may still carry one, unused).
    customer_branch_id BIGINT,
    document_date      DATE NOT NULL DEFAULT CURRENT_DATE,
    -- Orders only (draft receipts leave them empty): when to deliver, how urgent.
    delivery_date      DATE,
    priority           VARCHAR(10)
        CONSTRAINT ck_stock_draft_priority CHECK (priority IN ('URGENT', 'NORMAL', 'LOW')),
    reference_note     TEXT,
    client_request_id  UUID UNIQUE,                      -- submission token of the form that created it
    -- Stock comes into / goes out of this warehouse when confirmed.
    warehouse_id      BIGINT NOT NULL REFERENCES warehouse(id),
    created_by         BIGINT NOT NULL REFERENCES app_user(id),
    updated_by         BIGINT REFERENCES app_user(id),
    confirmed_by       BIGINT REFERENCES app_user(id),   -- may be the creator
    confirmed_at       TIMESTAMPTZ,
    cancel_reason      TEXT,
    created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    -- The branch is one of the draft's customer's.
    CONSTRAINT fk_stock_draft_branch FOREIGN KEY (customer_branch_id, customer_id)
        REFERENCES customer_branch (id, customer_id),
    CONSTRAINT ck_stock_draft_branch
        CHECK (transaction_type <> 'OUT' OR customer_branch_id IS NOT NULL),
    CONSTRAINT ck_stock_draft_delivery
        CHECK (transaction_type <> 'OUT' OR (delivery_date IS NOT NULL AND priority IS NOT NULL)),
    CONSTRAINT ck_stock_draft_delivery_date
        CHECK (delivery_date IS NULL OR delivery_date >= document_date)
);

CREATE INDEX idx_stock_draft_list ON stock_draft (transaction_type, customer_id, document_date DESC);
-- Which drafts a user may see (their warehouses).
CREATE INDEX idx_stock_draft_warehouse ON stock_draft (warehouse_id, transaction_type);

CREATE TABLE stock_draft_line (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    draft_id     BIGINT NOT NULL REFERENCES stock_draft(id) ON DELETE CASCADE,
    line_no      INT NOT NULL,
    product_id   BIGINT NOT NULL REFERENCES product(id),
    unit_id      BIGINT NOT NULL REFERENCES unit(id),
    qty_entered  NUMERIC(18,4) NOT NULL CHECK (qty_entered > 0),
    qty_base     NUMERIC(18,4) NOT NULL CHECK (qty_base > 0),
    expiry_date  DATE,                                  -- typed (receipt) or picked (order) for expiry items
    batch_no     VARCHAR(40),                           -- with the expiry date: typed (receipt) or picked (order)
    serials      JSONB NOT NULL DEFAULT '[]'::jsonb,    -- serial numbers, for serial-numbered items
    UNIQUE (draft_id, line_no)
);

ALTER TABLE stock_transaction
    ADD CONSTRAINT fk_stock_transaction_draft FOREIGN KEY (draft_id) REFERENCES stock_draft(id);

CREATE INDEX idx_stock_transaction_draft ON stock_transaction (draft_id);

-- Immutable ledger: every posted movement writes one row here (never updated/deleted).
-- seq is the order movements were posted in: created_at is the posting
-- transaction's start, shared by every movement of a document, so the stock
-- card and "balance after" need a strict order of their own.
CREATE SEQUENCE stock_movement_seq_seq AS BIGINT;

CREATE TABLE stock_movement (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    transaction_id  BIGINT NOT NULL REFERENCES stock_transaction(id),
    line_id      BIGINT NOT NULL REFERENCES stock_transaction_line(id),
    warehouse_id BIGINT NOT NULL REFERENCES warehouse(id),
    customer_id  BIGINT NOT NULL REFERENCES customer(id),
    product_id   BIGINT NOT NULL REFERENCES product(id),
    expiry_date  DATE,
    batch_no     VARCHAR(40),
    direction    movement_direction NOT NULL,
    qty_base     NUMERIC(18,4) NOT NULL CHECK (qty_base > 0),
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    seq          BIGINT NOT NULL DEFAULT nextval('stock_movement_seq_seq'),
    CONSTRAINT fk_movement_batch FOREIGN KEY (product_id, batch_no, expiry_date)
        REFERENCES product_batch (product_id, batch_no, expiry_date)
);

ALTER SEQUENCE stock_movement_seq_seq OWNED BY stock_movement.seq;

CREATE INDEX idx_movement_lookup ON stock_movement (warehouse_id, customer_id, product_id, expiry_date, batch_no);
CREATE INDEX idx_movement_transaction ON stock_movement (transaction_id);
CREATE UNIQUE INDEX uq_stock_movement_seq ON stock_movement (seq);
CREATE INDEX idx_movement_card ON stock_movement (product_id, warehouse_id, seq);
-- Receiving / cancelling reads a line's movements inside the posting transaction.
CREATE INDEX idx_movement_line ON stock_movement (line_id);

-- Cached balance, kept in sync with stock_movement in the same transaction (see fn_post_movement).
-- expiry_date / batch_no are NULL for products that don't track expiry (batch_no
-- also for stock from before batches). Generated columns collapse NULL to a fixed
-- sentinel so the primary key still enforces one row per (warehouse, customer,
-- product, expiry-date-or-none, batch-or-none).
CREATE TABLE stock_balance (
    warehouse_id BIGINT NOT NULL REFERENCES warehouse(id),
    customer_id  BIGINT NOT NULL REFERENCES customer(id),
    product_id   BIGINT NOT NULL REFERENCES product(id),
    expiry_date  DATE,
    expiry_key   DATE GENERATED ALWAYS AS (COALESCE(expiry_date, DATE '0001-01-01')) STORED,
    batch_no     VARCHAR(40),
    batch_key    VARCHAR(40) GENERATED ALWAYS AS (COALESCE(batch_no, '')) STORED,
    qty_base     NUMERIC(18,4) NOT NULL DEFAULT 0 CHECK (qty_base >= 0),
    -- Part of qty_base held for orders / delivery notes not delivered yet: the sum
    -- of stock_reservation (fn_reserve / fn_release_reservations). Available to
    -- anything else = qty_base - qty_reserved.
    qty_reserved NUMERIC(18,4) NOT NULL DEFAULT 0,
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (warehouse_id, customer_id, product_id, expiry_key, batch_key),
    CONSTRAINT ck_stock_balance_reserved CHECK (qty_reserved >= 0 AND qty_reserved <= qty_base)
);

-- In-transit balance while a TRANSFER is dispatched but not yet received.
CREATE TABLE in_transit_balance (
    transaction_id  BIGINT NOT NULL REFERENCES stock_transaction(id),
    product_id   BIGINT NOT NULL REFERENCES product(id),
    expiry_date  DATE,
    expiry_key   DATE GENERATED ALWAYS AS (COALESCE(expiry_date, DATE '0001-01-01')) STORED,
    batch_no     VARCHAR(40),
    batch_key    VARCHAR(40) GENERATED ALWAYS AS (COALESCE(batch_no, '')) STORED,
    qty_base     NUMERIC(18,4) NOT NULL CHECK (qty_base >= 0),
    PRIMARY KEY (transaction_id, product_id, expiry_key, batch_key)
);

-- Stock held for an Order line (draft_line_id) or, once the Order is confirmed,
-- its Delivery note line (line_id), until delivered or cancelled: per lot, or
-- per serial (qty 1). Written only by fn_reserve / fn_release_reservations, which
-- keep stock_balance.qty_reserved equal to the sum per balance key.
CREATE TABLE stock_reservation (
    id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    draft_line_id BIGINT REFERENCES stock_draft_line(id),
    line_id       BIGINT REFERENCES stock_transaction_line(id),
    warehouse_id  BIGINT NOT NULL REFERENCES warehouse(id),
    customer_id   BIGINT NOT NULL REFERENCES customer(id),
    product_id    BIGINT NOT NULL REFERENCES product(id),
    expiry_date   DATE,
    batch_no      VARCHAR(40),
    serial_id     BIGINT REFERENCES serial_number(id),
    qty_base      NUMERIC(18,4) NOT NULL CHECK (qty_base > 0),
    created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT ck_stock_reservation_holder CHECK ((draft_line_id IS NULL) <> (line_id IS NULL))
);

CREATE INDEX idx_reservation_draft_line ON stock_reservation (draft_line_id);
CREATE INDEX idx_reservation_line ON stock_reservation (line_id);
CREATE INDEX idx_reservation_balance ON stock_reservation (warehouse_id, customer_id, product_id);
-- A serial is held by one order / delivery note at a time.
CREATE UNIQUE INDEX uq_reservation_serial ON stock_reservation (serial_id) WHERE serial_id IS NOT NULL;

-- ----------------------------------------------------------------------------
-- TRIPS (Outbound › Trips; App\Services\Trips\TripService)
-- One truck run for one customer, from one warehouse, on one delivery date:
-- the driver, a cost typed by hand, a note and whether it is paid. It carries
-- Delivery notes of that customer, warehouse and date (Confirmed or Dispatched
-- when added); a trip changes nothing on its notes. A note is on one trip at a
-- time: unticking it on edit sets released_at. No cancel: a trip is only Not
-- paid or Paid. Numbered TRP-ACME-2026-000001 (doc_counter scope TRIP).
-- ----------------------------------------------------------------------------

CREATE TABLE trip (
    id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    doc_no            VARCHAR(50) NOT NULL UNIQUE,
    customer_id       BIGINT NOT NULL REFERENCES customer(id),
    warehouse_id      BIGINT NOT NULL REFERENCES warehouse(id),
    -- What the trip carries: Delivery notes (DELIVERY) or Transfers leaving its warehouse (TRANSFER), never both.
    trip_type         VARCHAR(10) NOT NULL DEFAULT 'DELIVERY'
        CONSTRAINT ck_trip_type CHECK (trip_type IN ('DELIVERY', 'TRANSFER')),
    trip_date         DATE NOT NULL,                -- the delivery date of its notes / transfers
    driver_id         BIGINT NOT NULL REFERENCES driver(id),
    cost              NUMERIC(12,2) NOT NULL CHECK (cost >= 0),
    note              VARCHAR(255),
    payment_status    VARCHAR(10) NOT NULL DEFAULT 'NOT_PAID' CHECK (payment_status IN ('NOT_PAID', 'PAID')),
    paid_at           TIMESTAMPTZ,
    paid_by           BIGINT REFERENCES app_user(id),
    -- Submission token of the form that created it: the same form submitted twice creates one trip.
    client_request_id UUID,
    created_by        BIGINT NOT NULL REFERENCES app_user(id),
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT uq_trip_client_request UNIQUE (client_request_id)
);

CREATE INDEX idx_trip_customer_date ON trip (customer_id, trip_date DESC);
CREATE INDEX idx_trip_warehouse_date ON trip (warehouse_id, trip_date DESC);
CREATE INDEX idx_trip_driver ON trip (driver_id);

CREATE TABLE trip_note (
    id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    trip_id         BIGINT NOT NULL REFERENCES trip(id),
    transaction_id  BIGINT NOT NULL REFERENCES stock_transaction(id),  -- a Delivery note or a Transfer (the trip's type)
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    released_at     TIMESTAMPTZ                     -- unticked on edit: no longer on this trip
);

CREATE INDEX idx_trip_note_trip ON trip_note (trip_id) WHERE released_at IS NULL;
-- A Delivery note is on one trip at a time.
CREATE UNIQUE INDEX uq_trip_note_active ON trip_note (transaction_id) WHERE released_at IS NULL;

-- ----------------------------------------------------------------------------
-- ANNOUNCEMENTS (Settings › Announcements; App\Models\Announcement)
-- A banner at the top of every page from starts_at until ends_at, to everyone,
-- staff only, or customer users (all, or one customer's). Title and message
-- per language; English is required and the fallback. Closing it lasts for
-- the session only: it shows again at the next sign-in.
-- ----------------------------------------------------------------------------

CREATE TABLE announcement (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    title_en    VARCHAR(120) NOT NULL,
    title_ar    VARCHAR(120),
    title_fr    VARCHAR(120),
    body_en     VARCHAR(1000) NOT NULL,
    body_ar     VARCHAR(1000),
    body_fr     VARCHAR(1000),
    style       VARCHAR(10) NOT NULL DEFAULT 'info',
    audience    VARCHAR(10) NOT NULL DEFAULT 'all',
    customer_id BIGINT REFERENCES customer(id),
    starts_at   TIMESTAMPTZ NOT NULL,
    ends_at     TIMESTAMPTZ NOT NULL,
    created_by  BIGINT NOT NULL REFERENCES app_user(id),
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT ck_announcement_style CHECK (style IN ('info', 'important', 'success')),
    CONSTRAINT ck_announcement_audience CHECK (audience IN ('all', 'staff', 'customers')),
    CONSTRAINT ck_announcement_dates CHECK (ends_at > starts_at),
    CONSTRAINT ck_announcement_customer CHECK (customer_id IS NULL OR audience = 'customers')
);

CREATE INDEX idx_announcement_active ON announcement (starts_at, ends_at);

-- ----------------------------------------------------------------------------
-- APPROVALS
-- ----------------------------------------------------------------------------

CREATE TABLE approval (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    transaction_id  BIGINT NOT NULL REFERENCES stock_transaction(id),
    requested_by BIGINT NOT NULL REFERENCES app_user(id),
    decided_by   BIGINT REFERENCES app_user(id),
    decision     approval_decision,
    reason       TEXT,
    requested_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    decided_at   TIMESTAMPTZ,
    CONSTRAINT chk_approver_not_requester CHECK (decided_by IS NULL OR decided_by <> requested_by)
);

-- Pending approvals, and the approver shown on reports.
CREATE INDEX idx_approval_transaction ON approval (transaction_id);

-- ----------------------------------------------------------------------------
-- AUDIT LOG
-- ----------------------------------------------------------------------------

CREATE TABLE audit_log (
    id          BIGSERIAL PRIMARY KEY,
    entity      VARCHAR(50) NOT NULL,
    entity_id   BIGINT NOT NULL,
    action      VARCHAR(30) NOT NULL,     -- CREATE, UPDATE, POST, APPROVE, REJECT, CANCEL
    user_id     BIGINT REFERENCES app_user(id),
    before_data JSONB,
    after_data  JSONB,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_audit_entity ON audit_log (entity, entity_id);
-- The audit log report: newest first, by period.
CREATE INDEX idx_audit_created ON audit_log (created_at DESC, id DESC);
-- Home's recent activity: one user's newest rows.
CREATE INDEX idx_audit_user ON audit_log (user_id, id DESC);

-- Login history: every sign-in, successful or not (App\Support\Auth\LoginLog).
-- user_id is NULL when the email matches no user. The password is never stored.
CREATE TABLE login_log (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id     BIGINT REFERENCES app_user(id) ON DELETE SET NULL,
    email       VARCHAR(255) NOT NULL,   -- as typed, trimmed and lower case
    result      VARCHAR(20) NOT NULL
                CHECK (result IN ('SUCCESS', 'WRONG_PASSWORD', 'UNKNOWN_EMAIL', 'INACTIVE', 'THROTTLED')),
    ip_address  VARCHAR(45) NOT NULL,
    -- ISO country of the IP (App\Support\Auth\IpCountry, MaxMind GeoLite2);
    -- NULL for local/private addresses or when the GeoLite2 file is missing.
    country     CHAR(2) CHECK (country ~ '^[A-Z]{2}$'),
    user_agent  VARCHAR(500),            -- browser / device, cut to 500 characters
    remember    BOOLEAN NOT NULL DEFAULT FALSE,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- The login history report: newest first, by period.
CREATE INDEX idx_login_log_created ON login_log (created_at DESC, id DESC);
CREATE INDEX idx_login_log_user ON login_log (user_id, id DESC);
-- Failed sign-ins from one address (password guessing).
CREATE INDEX idx_login_log_ip ON login_log (ip_address, created_at DESC);

-- In-app notifications (App\Support\Notifications\Notifier): one row per
-- recipient. kind ACTION = something waits for them (an approval request, an
-- Order / Draft receipt to confirm): every eligible user gets one, at most one
-- open row per record (an edit updates it), and all of them close
-- (resolved_at) when someone approves, rejects, confirms or cancels the
-- record. kind INFO = what happened to their own record (approved /
-- rejected): only read or unread. The text is built when shown, from event +
-- params, in the reader's language. Rows older than 90 days are deleted
-- nightly (notifications:prune).
CREATE TABLE notification (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id      BIGINT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
    kind         VARCHAR(10) NOT NULL CHECK (kind IN ('ACTION', 'INFO')),
    event        VARCHAR(40) NOT NULL,     -- e.g. approval.requested, draft.updated
    entity       VARCHAR(30) NOT NULL CHECK (entity IN ('stock_transaction', 'stock_draft')),
    entity_id    BIGINT NOT NULL,
    actor_id     BIGINT REFERENCES app_user(id) ON DELETE SET NULL,
    params       JSONB NOT NULL DEFAULT '{}'::jsonb,
    read_at      TIMESTAMPTZ,
    resolved_at  TIMESTAMPTZ,
    resolved_by  BIGINT REFERENCES app_user(id) ON DELETE SET NULL,
    outcome      VARCHAR(20),              -- APPROVED, REJECTED, CONFIRMED, CANCELLED (resolved rows)
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- The bell and the Notifications page: one user's newest first.
CREATE INDEX idx_notification_user ON notification (user_id, updated_at DESC, id DESC);
-- The unread count.
CREATE INDEX idx_notification_unread ON notification (user_id) WHERE read_at IS NULL AND resolved_at IS NULL;
-- Closing every open row of a record.
CREATE INDEX idx_notification_open_entity ON notification (entity, entity_id) WHERE resolved_at IS NULL;
-- One open "waits for you" row per person and record.
CREATE UNIQUE INDEX uq_notification_open ON notification (user_id, entity, entity_id) WHERE kind = 'ACTION' AND resolved_at IS NULL;
-- Pruning.
CREATE INDEX idx_notification_created ON notification (created_at);

-- ----------------------------------------------------------------------------
-- IMPORT (Excel staging)
-- ----------------------------------------------------------------------------

-- The staged import (App\Imports\ImportEngine).
-- import_job.status: UPLOADED (queued / being read) -> VALIDATED -> CONFIRMED,
-- or FAILED (unreadable, wrong template, too many rows).
CREATE TABLE import_job (
    id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    job_type     VARCHAR(30) NOT NULL,   -- PRODUCT, OPENING_BALANCE
    file_name    VARCHAR(255) NOT NULL,
    status       VARCHAR(20) NOT NULL DEFAULT 'UPLOADED', -- UPLOADED, VALIDATED, CONFIRMED, FAILED
    created_by   BIGINT NOT NULL REFERENCES app_user(id),
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    confirmed_at TIMESTAMPTZ,
    disk           VARCHAR(50),          -- where the uploaded file is kept
    path           VARCHAR(500),
    total_rows     INT NOT NULL DEFAULT 0,   -- reading progress
    processed_rows INT NOT NULL DEFAULT 0,
    error_message  TEXT,                 -- why a file was refused
    headers        JSONB,                -- column headers as uploaded (for the error report)
    warehouse_ids  JSONB,                -- warehouses an opening-balance file touches (who may see the job)
    result         JSONB,                -- what was created
    confirmed_by   BIGINT REFERENCES app_user(id)
);

CREATE INDEX idx_import_job_created ON import_job (job_type, created_at DESC);

-- import_row.status: PENDING -> VALID | WARNING | ERROR -> IMPORTED.
CREATE TABLE import_row (
    id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    job_id     BIGINT NOT NULL REFERENCES import_job(id) ON DELETE CASCADE,
    row_no     INT NOT NULL,
    payload    JSONB NOT NULL,
    status     VARCHAR(20) NOT NULL DEFAULT 'PENDING', -- PENDING, VALID, WARNING, ERROR, IMPORTED
    message    TEXT,
    UNIQUE (job_id, row_no)
);

CREATE INDEX idx_import_row_status ON import_row (job_id, status);

-- ----------------------------------------------------------------------------
-- TRANSLATIONS (generic, for any entity field beyond product name_en/ar/fr)
-- ----------------------------------------------------------------------------

CREATE TABLE translation (
    entity      VARCHAR(50) NOT NULL,
    entity_id   BIGINT NOT NULL,
    lang        VARCHAR(5) NOT NULL,
    field       VARCHAR(50) NOT NULL,
    text        TEXT NOT NULL,
    PRIMARY KEY (entity, entity_id, lang, field)
);

-- ----------------------------------------------------------------------------
-- LARAVEL'S OWN TABLES (cache, queue, sessions, password resets)
-- ----------------------------------------------------------------------------
-- As Laravel's default migrations create them on PostgreSQL. There is no
-- `users` table: app_user replaces it. sessions.user_id is app_user.id
-- (no foreign key, as in Laravel's default).

CREATE TABLE cache (
    key        VARCHAR(255) PRIMARY KEY,
    value      TEXT NOT NULL,
    expiration INTEGER NOT NULL
);

CREATE INDEX cache_expiration_index ON cache (expiration);

CREATE TABLE cache_locks (
    key        VARCHAR(255) PRIMARY KEY,
    owner      VARCHAR(255) NOT NULL,
    expiration INTEGER NOT NULL
);

CREATE INDEX cache_locks_expiration_index ON cache_locks (expiration);

CREATE TABLE jobs (
    id           BIGSERIAL PRIMARY KEY,
    queue        VARCHAR(255) NOT NULL,
    payload      TEXT NOT NULL,
    attempts     SMALLINT NOT NULL,
    reserved_at  INTEGER,
    available_at INTEGER NOT NULL,
    created_at   INTEGER NOT NULL
);

CREATE INDEX jobs_queue_index ON jobs (queue);

CREATE TABLE job_batches (
    id             VARCHAR(255) PRIMARY KEY,
    name           VARCHAR(255) NOT NULL,
    total_jobs     INTEGER NOT NULL,
    pending_jobs   INTEGER NOT NULL,
    failed_jobs    INTEGER NOT NULL,
    failed_job_ids TEXT NOT NULL,
    options        TEXT,
    cancelled_at   INTEGER,
    created_at     INTEGER NOT NULL,
    finished_at    INTEGER
);

CREATE TABLE failed_jobs (
    id         BIGSERIAL PRIMARY KEY,
    uuid       VARCHAR(255) NOT NULL,
    connection TEXT NOT NULL,
    queue      TEXT NOT NULL,
    payload    TEXT NOT NULL,
    exception  TEXT NOT NULL,
    failed_at  TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT failed_jobs_uuid_unique UNIQUE (uuid)
);

CREATE TABLE password_reset_tokens (
    email      VARCHAR(255) PRIMARY KEY,
    token      VARCHAR(255) NOT NULL,
    created_at TIMESTAMP(0) WITHOUT TIME ZONE
);

CREATE TABLE sessions (
    id            VARCHAR(255) PRIMARY KEY,
    user_id       BIGINT,
    ip_address    VARCHAR(45),
    user_agent    TEXT,
    payload       TEXT NOT NULL,
    last_activity INTEGER NOT NULL
);

CREATE INDEX sessions_user_id_index ON sessions (user_id);
CREATE INDEX sessions_last_activity_index ON sessions (last_activity);

-- ============================================================================
-- DAILY TRACKER (pallet movements; App\Services\Pallets\PalletLedgerService)
-- Replaces the per-day Excel trackers: what came in and went out per
-- warehouse + customer + storage status ("scope"), in pallets, loose boxes,
-- pieces, CBM, wrapped pallets, handled-only pallets and overtime. Only
-- pallets make the balance; the rest is recorded and totalled. Separate from
-- the item stock (stock_movement): nothing here touches it.
--   - Each row links an existing Receipt / Delivery note / Transfer (rows
--     imported from the old files may keep the old number as text), except an
--     Opening (one per scope, its first movement) and an adjustment (a count).
--   - The balance is never typed: pallet_day is rebuilt from the movements by
--     fn_pallet_recalc, which refuses any day ending below 0.
--   - A month closed for a warehouse (pallet_month_close) can't be changed.
--   - Rows are never deleted: deleting sets deleted_at (kept for the audit).
-- ============================================================================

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
    external_doc_no     VARCHAR(50),                   -- imported rows whose operation isn't in the system
    other_warehouse_id  BIGINT REFERENCES warehouse(id), -- a transfer's other side (all its transfers share it)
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
        CHECK (external_doc_no IS NULL OR source = 'IMPORT'),
    CONSTRAINT ck_pallet_movement_deleted
        CHECK (deleted_at IS NULL OR (deleted_by IS NOT NULL AND delete_reason IS NOT NULL))
);

CREATE INDEX idx_pallet_movement_scope ON pallet_movement (warehouse_id, customer_id, storage_status, movement_date) WHERE deleted_at IS NULL;
CREATE INDEX idx_pallet_movement_date ON pallet_movement (movement_date DESC, id DESC) WHERE deleted_at IS NULL;
-- One Opening per scope.
CREATE UNIQUE INDEX uq_pallet_opening ON pallet_movement (warehouse_id, customer_id, storage_status)
    WHERE movement_type = 'OPENING' AND deleted_at IS NULL;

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
-- checks the same first, with translated messages). Its operations are checked
-- on pallet_movement_operation.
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

CREATE TRIGGER trg_validate_pallet_movement
    BEFORE INSERT OR UPDATE ON pallet_movement
    FOR EACH ROW EXECUTE FUNCTION fn_validate_pallet_movement();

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

-- Movements of a closed month, or of any month before one (its balance carries
-- into the closed one), can't be added, changed or deleted (old and new date).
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

CREATE TRIGGER trg_pallet_period_lock
    BEFORE INSERT OR UPDATE OR DELETE ON pallet_movement
    FOR EACH ROW EXECUTE FUNCTION fn_pallet_period_lock();

-- ============================================================================
-- CORE POSTING LOGIC
-- ============================================================================

-- Applies one movement to stock_balance atomically, blocking negative stock.
CREATE OR REPLACE FUNCTION fn_apply_balance(
    p_warehouse_id BIGINT,
    p_customer_id  BIGINT,
    p_product_id   BIGINT,
    p_expiry_date  DATE,
    p_batch_no     VARCHAR,
    p_direction    movement_direction,
    p_qty_base     NUMERIC
) RETURNS VOID AS $$
DECLARE
    v_current  NUMERIC(18,4);
    v_reserved NUMERIC(18,4);
    v_delta    NUMERIC(18,4);
BEGIN
    v_delta := CASE WHEN p_direction = 'IN' THEN p_qty_base ELSE -p_qty_base END;

    -- Lock the balance row (or create it) before checking/adjusting, to prevent
    -- two concurrent postings from both passing the negative-stock check.
    -- ON CONFLICT targets the generated expiry_key / batch_key columns via the primary key.
    INSERT INTO stock_balance (warehouse_id, customer_id, product_id, expiry_date, batch_no, qty_base)
    VALUES (p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, 0)
    ON CONFLICT (warehouse_id, customer_id, product_id, expiry_key, batch_key) DO NOTHING;

    SELECT qty_base, qty_reserved INTO v_current, v_reserved
    FROM stock_balance
    WHERE warehouse_id = p_warehouse_id AND customer_id = p_customer_id
      AND product_id = p_product_id
      AND expiry_key = COALESCE(p_expiry_date, DATE '0001-01-01')
      AND batch_key = COALESCE(p_batch_no, '')
    FOR UPDATE;

    IF v_current + v_delta < 0 THEN
        RAISE EXCEPTION 'Negative stock blocked: warehouse=%, customer=%, product=%, expiry=%, batch=%, available=%, requested_out=%',
            p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, v_current, p_qty_base;
    END IF;

    -- Stock reserved for orders / delivery notes can only leave once released.
    IF v_delta < 0 AND v_current + v_delta < v_reserved THEN
        RAISE EXCEPTION 'Reserved stock blocked: warehouse=%, customer=%, product=%, expiry=%, batch=%, available=%, requested_out=%',
            p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, v_current - v_reserved, p_qty_base;
    END IF;

    UPDATE stock_balance
       SET qty_base = v_current + v_delta, updated_at = now()
     WHERE warehouse_id = p_warehouse_id AND customer_id = p_customer_id
       AND product_id = p_product_id
       AND expiry_key = COALESCE(p_expiry_date, DATE '0001-01-01')
       AND batch_key = COALESCE(p_batch_no, '');
END;
$$ LANGUAGE plpgsql;

-- Posts a stock_transaction: for every line, writes an immutable stock_movement
-- and updates stock_balance. Called by the application after status checks
-- and approval (if required) have passed. p_expiry_date / p_batch_no are NULL
-- for products that don't track expiry (stock_balance.expiry_key / batch_key
-- turn them into sentinels); p_batch_no is NULL for stock without a batch.
CREATE OR REPLACE FUNCTION fn_post_movement(
    p_transaction_id BIGINT,
    p_line_id     BIGINT,
    p_warehouse_id BIGINT,
    p_customer_id  BIGINT,
    p_product_id   BIGINT,
    p_expiry_date  DATE,
    p_batch_no     VARCHAR,
    p_direction    movement_direction,
    p_qty_base     NUMERIC
) RETURNS BIGINT AS $$
DECLARE
    v_movement_id BIGINT;
BEGIN
    IF EXISTS (SELECT 1 FROM product WHERE id = p_product_id AND is_service) THEN
        RAISE EXCEPTION 'Service item has no stock (product_id=%)', p_product_id;
    END IF;

    PERFORM fn_apply_balance(p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, p_direction, p_qty_base);

    INSERT INTO stock_movement (transaction_id, line_id, warehouse_id, customer_id, product_id, expiry_date, batch_no, direction, qty_base)
    VALUES (p_transaction_id, p_line_id, p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, p_direction, p_qty_base)
    RETURNING id INTO v_movement_id;

    RETURN v_movement_id;
END;
$$ LANGUAGE plpgsql;

-- Reserves stock for an order line (p_draft_line_id) or a delivery note line
-- (p_line_id): rows in stock_reservation (one, or one per serial in
-- p_serial_ids) and qty_reserved on the balance, locked, never more than what
-- is not reserved yet. Called only through App\Services\Stock\Reservations.
CREATE OR REPLACE FUNCTION fn_reserve(
    p_draft_line_id BIGINT,
    p_line_id       BIGINT,
    p_warehouse_id  BIGINT,
    p_customer_id   BIGINT,
    p_product_id    BIGINT,
    p_expiry_date   DATE,
    p_batch_no      VARCHAR,
    p_serial_ids    BIGINT[],
    p_qty_base      NUMERIC
) RETURNS VOID AS $$
DECLARE
    v_current  NUMERIC(18,4);
    v_reserved NUMERIC(18,4);
BEGIN
    SELECT qty_base, qty_reserved INTO v_current, v_reserved
    FROM stock_balance
    WHERE warehouse_id = p_warehouse_id AND customer_id = p_customer_id
      AND product_id = p_product_id
      AND expiry_key = COALESCE(p_expiry_date, DATE '0001-01-01')
      AND batch_key = COALESCE(p_batch_no, '')
    FOR UPDATE;

    IF NOT FOUND OR v_reserved + p_qty_base > v_current THEN
        RAISE EXCEPTION 'Reserved stock exceeded: warehouse=%, customer=%, product=%, expiry=%, batch=%, available=%, requested=%',
            p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, COALESCE(v_current - v_reserved, 0), p_qty_base;
    END IF;

    UPDATE stock_balance
       SET qty_reserved = v_reserved + p_qty_base, updated_at = now()
     WHERE warehouse_id = p_warehouse_id AND customer_id = p_customer_id
       AND product_id = p_product_id
       AND expiry_key = COALESCE(p_expiry_date, DATE '0001-01-01')
       AND batch_key = COALESCE(p_batch_no, '');

    IF p_serial_ids IS NULL OR cardinality(p_serial_ids) = 0 THEN
        INSERT INTO stock_reservation (draft_line_id, line_id, warehouse_id, customer_id, product_id, expiry_date, batch_no, qty_base)
        VALUES (p_draft_line_id, p_line_id, p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, p_qty_base);
    ELSE
        IF cardinality(p_serial_ids) <> p_qty_base THEN
            RAISE EXCEPTION 'One reservation per serial: % serials for %', cardinality(p_serial_ids), p_qty_base;
        END IF;

        INSERT INTO stock_reservation (draft_line_id, line_id, warehouse_id, customer_id, product_id, expiry_date, batch_no, serial_id, qty_base)
        SELECT p_draft_line_id, p_line_id, p_warehouse_id, p_customer_id, p_product_id, p_expiry_date, p_batch_no, s, 1
          FROM unnest(p_serial_ids) AS s;
    END IF;
END;
$$ LANGUAGE plpgsql;

-- Releases reservations: the rows go, qty_reserved goes down by their
-- quantities. Balances are locked in key order first, so two releases never
-- wait for each other in opposite orders.
CREATE OR REPLACE FUNCTION fn_release_reservations(p_ids BIGINT[]) RETURNS VOID AS $$
BEGIN
    PERFORM 1
       FROM stock_balance b
       JOIN (SELECT DISTINCT warehouse_id, customer_id, product_id,
                    COALESCE(expiry_date, DATE '0001-01-01') AS expiry_key, COALESCE(batch_no, '') AS batch_key
               FROM stock_reservation WHERE id = ANY (p_ids)) k
         ON k.warehouse_id = b.warehouse_id AND k.customer_id = b.customer_id AND k.product_id = b.product_id
        AND k.expiry_key = b.expiry_key AND k.batch_key = b.batch_key
      ORDER BY b.warehouse_id, b.customer_id, b.product_id, b.expiry_key, b.batch_key
        FOR UPDATE OF b;

    WITH gone AS (
        DELETE FROM stock_reservation WHERE id = ANY (p_ids) RETURNING *
    ), released AS (
        SELECT warehouse_id, customer_id, product_id,
               COALESCE(expiry_date, DATE '0001-01-01') AS expiry_key, COALESCE(batch_no, '') AS batch_key,
               SUM(qty_base) AS qty
          FROM gone
         GROUP BY 1, 2, 3, 4, 5
    )
    UPDATE stock_balance b
       SET qty_reserved = b.qty_reserved - r.qty, updated_at = now()
      FROM released r
     WHERE b.warehouse_id = r.warehouse_id AND b.customer_id = r.customer_id AND b.product_id = r.product_id
       AND b.expiry_key = r.expiry_key AND b.batch_key = r.batch_key;
END;
$$ LANGUAGE plpgsql;

-- Resolves the applicable approval threshold for a product/customer/transaction_type
-- using the PRODUCT -> CUSTOMER -> GLOBAL priority described in the SRS.
CREATE OR REPLACE FUNCTION fn_resolve_threshold(
    p_product_id BIGINT,
    p_customer_id BIGINT,
    p_transaction_type VARCHAR(30)
) RETURNS NUMERIC AS $$
DECLARE
    v_threshold NUMERIC(18,4);
BEGIN
    -- 1. Product-level override (stored directly on product for the common case)
    SELECT approval_threshold_qty INTO v_threshold FROM product WHERE id = p_product_id;
    IF v_threshold IS NOT NULL THEN
        RETURN v_threshold;
    END IF;

    -- 1b. Product-scoped row in approval_threshold (finer-grained, per transaction_type)
    SELECT qty_base INTO v_threshold FROM approval_threshold
     WHERE scope = 'PRODUCT' AND scope_id = p_product_id AND transaction_type = p_transaction_type;
    IF v_threshold IS NOT NULL THEN
        RETURN v_threshold;
    END IF;

    -- 2. Customer-level default
    SELECT qty_base INTO v_threshold FROM approval_threshold
     WHERE scope = 'CUSTOMER' AND scope_id = p_customer_id AND transaction_type = p_transaction_type;
    IF v_threshold IS NOT NULL THEN
        RETURN v_threshold;
    END IF;

    -- 3. Global default
    SELECT qty_base INTO v_threshold FROM approval_threshold
     WHERE scope = 'GLOBAL' AND scope_id IS NULL AND transaction_type = p_transaction_type;

    RETURN v_threshold; -- may be NULL -> no threshold configured -> app treats as "always require approval" or "never", per config
END;
$$ LANGUAGE plpgsql;


-- ============================================================================
-- SEED DATA (minimal, illustrative — roles, permissions, units)
-- ============================================================================


INSERT INTO transaction_type (code, name, requires_destination_warehouse, requires_dispatch_receive, supports_approval_threshold, display_order, posting_direction, uses_expired, delivery_steps) VALUES
    ('OPENING_BALANCE', 'Opening Balance', FALSE, FALSE, FALSE, 1, 'IN',  FALSE, FALSE),
    ('IN',              'Receiving (IN)',  FALSE, FALSE, FALSE, 2, 'IN',  FALSE, FALSE),
    ('OUT',             'Delivery note (OUT)', FALSE, FALSE, FALSE, 3, 'OUT', FALSE, TRUE),
    ('TRANSFER',        'Transfer',        TRUE,  TRUE,  FALSE, 4, NULL,  FALSE, FALSE),
    ('DAMAGE',          'Damage',          FALSE, FALSE, TRUE,  5, 'OUT', TRUE,  FALSE),
    ('ADJUSTMENT',      'Adjustment',      FALSE, FALSE, TRUE,  6, NULL,  FALSE, FALSE);

INSERT INTO transaction_status (code, name, is_terminal, affects_stock, display_order) VALUES
    ('DRAFT',            'Draft',             FALSE, FALSE, 1),
    ('PENDING_APPROVAL', 'Pending Approval',  FALSE, FALSE, 2),
    ('APPROVED',         'Approved',          FALSE, FALSE, 3),
    ('REJECTED',         'Rejected',          TRUE,  FALSE, 4),
    ('DISPATCHED',       'Dispatched',        FALSE, TRUE,  5),
    ('RECEIVED',         'Received',          FALSE, FALSE, 6),
    ('POSTED',           'Posted',            TRUE,  TRUE,  7),
    ('CANCELLED',        'Cancelled',         TRUE,  FALSE, 8),
    -- Delivery note confirmed from an Order: reserved, not delivered yet.
    ('CONFIRMED',        'Confirmed',         FALSE, FALSE, 9);

INSERT INTO storage_status (code, temp_min_c, temp_max_c, display_order) VALUES
    ('AMBIENT',      15,  25, 1),
    ('COOL',          8,  15, 2),
    ('CHILLED',       2,   8, 3),
    ('FROZEN',      -25, -18, 4),
    ('DEEP_FROZEN', -40, -30, 5);

-- Daily tracker movement types (pallet_movement_type): direction, the operation
-- each links and the statuses it may have then.
INSERT INTO pallet_movement_type (code, direction, document_type, document_statuses, is_opening, is_adjustment, display_order) VALUES
    ('OPENING',        'IN',  NULL,       NULL,                                    TRUE,  FALSE, 1),
    ('RECEIPT',        'IN',  'IN',       ARRAY['POSTED'],                         FALSE, FALSE, 2),
    ('TRANSFER_IN',    'IN',  'TRANSFER', ARRAY['DISPATCHED', 'RECEIVED', 'POSTED'], FALSE, FALSE, 3),
    ('DELIVERY',       'OUT', 'OUT',      ARRAY['DISPATCHED', 'POSTED'],           FALSE, FALSE, 4),
    ('TRANSFER_OUT',   'OUT', 'TRANSFER', ARRAY['DISPATCHED', 'RECEIVED', 'POSTED'], FALSE, FALSE, 5),
    ('ADJUSTMENT_IN',  'IN',  NULL,       NULL,                                    FALSE, TRUE,  6),
    ('ADJUSTMENT_OUT', 'OUT', NULL,       NULL,                                    FALSE, TRUE,  7);

INSERT INTO role (code, name, is_system) VALUES
    ('ADMIN', 'Administrator', TRUE),
    ('MANAGER', 'Warehouse Manager', TRUE),
    ('OPERATOR', 'Warehouse Operator', TRUE),
    ('DATA_ENTRY', 'Data Entry', TRUE),
    ('AUDITOR', 'Auditor', TRUE),
    ('CUSTOMER', 'Customer (portal, future)', TRUE);

INSERT INTO unit (code, name) VALUES
    ('PC', 'Piece'),
    ('BOX', 'Box'),
    ('PLT', 'Pallet'),
    ('KG', 'Kilogram'),
    ('CTN', 'Carton');

-- module = the section of Settings › Roles: STOCK (the Stock page), one per
-- document type and draft kind, then items, master data, reports, admin.
INSERT INTO permission (code, description, module) VALUES
    ('stock.view', 'View stock balances', 'STOCK'),
    ('stock.item.view', 'Open an item''s stock in a warehouse (from Stock and Stock by expiry)', 'STOCK'),
    -- Each type: its list, details and print pages (view; creating / approving
    -- it opens them too), what it lets the user do, and cancelling it.
    ('draft.in.view', 'View draft receipts', 'DRAFT_IN'),
    ('draft.in.create', 'Create and edit draft receipts', 'DRAFT_IN'),
    ('draft.in.confirm', 'Confirm draft receipts (creates the receipts)', 'DRAFT_IN'),
    ('draft.in.cancel', 'Cancel draft receipts', 'DRAFT_IN'),
    ('stock.in.view', 'View receipts', 'IN'),
    ('stock.in.create', 'Create IN documents', 'IN'),
    ('stock.in.cancel', 'Cancel receipts', 'IN'),
    ('draft.out.view', 'View orders', 'DRAFT_OUT'),
    ('draft.out.create', 'Create and edit orders', 'DRAFT_OUT'),
    ('draft.out.confirm', 'Confirm orders (creates the delivery notes)', 'DRAFT_OUT'),
    ('draft.out.cancel', 'Cancel orders', 'DRAFT_OUT'),
    ('draft.out.activity', 'See the activity of an order (created, edited, confirmed...)', 'DRAFT_OUT'),
    ('stock.out.view', 'View delivery notes', 'OUT'),
    ('stock.out.create', 'Dispatch delivery notes and confirm delivery (they are created from orders)', 'OUT'),
    ('stock.out.cancel', 'Cancel delivery notes', 'OUT'),
    -- Change a Confirmed (not dispatched) note through its Order; ADMIN only by default.
    ('stock.out.edit', 'Edit confirmed delivery notes (before dispatch), with their order', 'OUT'),
    -- A transfer In transit is taken back by whoever may dispatch it: no cancel permission.
    ('stock.transfer.view', 'View transfers', 'TRANSFER'),
    ('stock.transfer.dispatch', 'Dispatch a transfer', 'TRANSFER'),
    ('stock.transfer.receive', 'Receive a transfer', 'TRANSFER'),
    -- Adjustments and damage can't be cancelled (count again instead).
    ('stock.adjustment.view', 'View adjustments', 'ADJUSTMENT'),
    ('stock.adjustment.create', 'Create adjustment documents', 'ADJUSTMENT'),
    ('stock.adjustment.approve', 'Approve adjustment documents', 'ADJUSTMENT'),
    ('stock.damage.view', 'View damage documents', 'DAMAGE'),
    ('stock.damage.create', 'Create damage documents', 'DAMAGE'),
    ('stock.damage.approve', 'Approve damage documents', 'DAMAGE'),
    ('stock.opening.view', 'View opening balances', 'OPENING_BALANCE'),
    ('stock.opening.create', 'Create opening balance documents', 'OPENING_BALANCE'),
    ('stock.opening.cancel', 'Cancel opening balances', 'OPENING_BALANCE'),
    ('product.manage', 'Create/edit products', 'PRODUCT'),
    ('product.import', 'Import products from Excel', 'PRODUCT'),
    ('masterdata.manage', 'Manage warehouses, customers and units', 'MASTERDATA'),
    ('driver.view', 'View drivers', 'DRIVER'),
    ('driver.create', 'Add drivers', 'DRIVER'),
    ('driver.edit', 'Edit drivers', 'DRIVER'),
    ('driver.delete', 'Delete drivers', 'DRIVER'),
    ('trip.view', 'View trips', 'TRIP'),
    ('trip.create', 'Create trips', 'TRIP'),
    ('trip.edit', 'Edit trips and their payment status', 'TRIP'),
    ('pallet.view', 'View the daily tracker', 'PALLET'),
    ('pallet.create', 'Add daily tracker movements', 'PALLET'),
    ('pallet.edit', 'Edit daily tracker movements (open months)', 'PALLET'),
    ('pallet.adjust', 'Adjust pallets after a count', 'PALLET'),
    ('pallet.opening', 'Set the opening pallets', 'PALLET'),
    ('pallet.close', 'Close a month of the daily tracker', 'PALLET'),
    ('pallet.reopen', 'Reopen a closed month of the daily tracker', 'PALLET'),
    ('pallet.delete', 'Delete daily tracker movements (open months)', 'PALLET'),
    -- One per report (Report::permission(): report.<key>.view; Stock on hand is
    -- the Stock page, stock.view). The owner dashboard: only ADMIN at first.
    ('report.stock_by_expiry.view', 'View stock by expiry', 'REPORT'),
    ('report.stock_card.view', 'View the stock card report', 'REPORT'),
    ('report.backdated_stock.view', 'View the backdated stock expiry report', 'REPORT'),
    ('report.expiry.view', 'View the expiry report', 'REPORT'),
    ('report.dormant_stock.view', 'View the dormant stock report', 'REPORT'),
    ('report.damage.view', 'View the damage report', 'REPORT'),
    ('report.adjustments.view', 'View the adjustments report', 'REPORT'),
    ('report.transfers_in_transit.view', 'View the transfers in transit report', 'REPORT'),
    ('report.transfer_shortages.view', 'View the transfer shortages report', 'REPORT'),
    ('report.delivery_differences.view', 'View the delivery discrepancies report', 'REPORT'),
    ('report.order_lines.view', 'View the order details report', 'REPORT'),
    ('report.delivery_note_lines.view', 'View the delivery note details report', 'REPORT'),
    ('report.draft_receipt_lines.view', 'View the draft receipt details report', 'REPORT'),
    ('report.receipt_lines.view', 'View the receipt details report', 'REPORT'),
    ('report.opening_balance_lines.view', 'View the opening balance details report', 'REPORT'),
    ('report.trip_cost.view', 'View the trip cost by driver report', 'REPORT'),
    ('report.notes_without_trip.view', 'View the delivery notes without a trip report', 'REPORT'),
    ('report.daily_tracker.view', 'View the daily tracker sheet', 'REPORT'),
    ('report.tracker_monthly.view', 'View the daily tracker monthly summary', 'REPORT'),
    ('report.tracker_transfers.view', 'View the unmatched transfers report', 'REPORT'),
    ('audit.view', 'View audit log', 'REPORT'),
    -- Not in the "every report" grant below: ADMIN and AUDITOR only.
    ('report.login_history.view', 'View the login history', 'REPORT'),
    ('dashboard.view', 'View the owner dashboard', 'REPORT'),
    ('announcement.view', 'View announcements', 'ANNOUNCEMENT'),
    ('announcement.create', 'Add announcements', 'ANNOUNCEMENT'),
    ('announcement.edit', 'Edit announcements', 'ANNOUNCEMENT'),
    ('announcement.delete', 'Delete announcements', 'ANNOUNCEMENT'),
    ('admin.users.manage', 'Manage users and roles', 'ADMIN'),
    ('admin.settings.manage', 'Manage thresholds and system settings', 'ADMIN');

-- Default grants for the system roles. ADMIN gets every permission.
INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id FROM role r CROSS JOIN permission p WHERE r.code = 'ADMIN';

INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id
  FROM (VALUES
    ('MANAGER', 'stock.in.create'), ('MANAGER', 'stock.out.create'),
    ('MANAGER', 'stock.transfer.dispatch'), ('MANAGER', 'stock.transfer.receive'),
    ('MANAGER', 'stock.damage.create'), ('MANAGER', 'stock.damage.approve'),
    ('MANAGER', 'stock.adjustment.create'), ('MANAGER', 'stock.adjustment.approve'),
    ('MANAGER', 'stock.opening.create'), ('MANAGER', 'stock.view'),
    ('MANAGER', 'masterdata.manage'), ('MANAGER', 'product.manage'), ('MANAGER', 'product.import'),
    ('MANAGER', 'stock.in.cancel'), ('MANAGER', 'stock.out.cancel'), ('MANAGER', 'stock.opening.cancel'),
    ('MANAGER', 'draft.in.create'), ('MANAGER', 'draft.in.confirm'),
    ('MANAGER', 'draft.out.create'), ('MANAGER', 'draft.out.confirm'),
    ('OPERATOR', 'draft.in.create'), ('OPERATOR', 'draft.out.create'),
    ('CUSTOMER', 'draft.in.create'), ('CUSTOMER', 'draft.out.create'),
    -- Cancelling a draft: at first whoever may create one.
    ('MANAGER', 'draft.in.cancel'), ('MANAGER', 'draft.out.cancel'),
    ('OPERATOR', 'draft.in.cancel'), ('OPERATOR', 'draft.out.cancel'),
    ('CUSTOMER', 'draft.in.cancel'), ('CUSTOMER', 'draft.out.cancel'),
    ('MANAGER', 'draft.in.view'), ('MANAGER', 'draft.out.view'),
    ('OPERATOR', 'draft.in.view'), ('OPERATOR', 'draft.out.view'),
    ('CUSTOMER', 'draft.in.view'), ('CUSTOMER', 'draft.out.view'),
    ('OPERATOR', 'stock.in.create'), ('OPERATOR', 'stock.out.create'),
    ('OPERATOR', 'stock.damage.create'), ('OPERATOR', 'stock.adjustment.create'),
    ('OPERATOR', 'stock.transfer.dispatch'), ('OPERATOR', 'stock.transfer.receive'),
    ('OPERATOR', 'stock.view'),
    ('DATA_ENTRY', 'product.manage'), ('DATA_ENTRY', 'product.import'),
    ('DATA_ENTRY', 'masterdata.manage'), ('DATA_ENTRY', 'stock.view'),
    -- Drivers: whoever manages master data.
    ('MANAGER', 'driver.view'), ('MANAGER', 'driver.create'), ('MANAGER', 'driver.edit'), ('MANAGER', 'driver.delete'),
    ('DATA_ENTRY', 'driver.view'), ('DATA_ENTRY', 'driver.create'), ('DATA_ENTRY', 'driver.edit'), ('DATA_ENTRY', 'driver.delete'),
    -- Trips: the same roles as drivers.
    ('MANAGER', 'trip.view'), ('MANAGER', 'trip.create'), ('MANAGER', 'trip.edit'),
    ('DATA_ENTRY', 'trip.view'), ('DATA_ENTRY', 'trip.create'), ('DATA_ENTRY', 'trip.edit'),
    -- Daily tracker: managers run it (adjust, opening, month close); data entry
    -- keeps it up to date; operators add movements; auditors look. Reopen: ADMIN.
    ('MANAGER', 'pallet.view'), ('MANAGER', 'pallet.create'), ('MANAGER', 'pallet.edit'), ('MANAGER', 'pallet.delete'),
    ('MANAGER', 'pallet.adjust'), ('MANAGER', 'pallet.opening'), ('MANAGER', 'pallet.close'),
    ('DATA_ENTRY', 'pallet.view'), ('DATA_ENTRY', 'pallet.create'), ('DATA_ENTRY', 'pallet.edit'), ('DATA_ENTRY', 'pallet.delete'),
    ('DATA_ENTRY', 'report.daily_tracker.view'), ('DATA_ENTRY', 'report.tracker_monthly.view'), ('DATA_ENTRY', 'report.tracker_transfers.view'),
    ('OPERATOR', 'pallet.view'), ('OPERATOR', 'pallet.create'),
    ('AUDITOR', 'pallet.view'),
    ('AUDITOR', 'stock.view'), ('AUDITOR', 'audit.view'), ('AUDITOR', 'report.login_history.view'),
    ('AUDITOR', 'stock.in.cancel'), ('AUDITOR', 'stock.out.cancel'), ('AUDITOR', 'stock.opening.cancel'),
    ('CUSTOMER', 'stock.view')
  ) AS g (role_code, permission_code)
  JOIN role r ON r.code = g.role_code
  JOIN permission p ON p.code = g.permission_code;

-- Every report: the roles that see reports (MANAGER, AUDITOR).
INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id
  FROM role r
  JOIN permission p ON p.code LIKE 'report.%.view' AND p.code <> 'report.login_history.view'
 WHERE r.code IN ('MANAGER', 'AUDITOR');

-- Trip reports: also every other role that works on trips (trip cost: whoever
-- enters costs and marks them paid; notes without a trip: whoever sees trips).
INSERT INTO role_permission (role_id, permission_id)
SELECT rp.role_id, p.id
  FROM role_permission rp
  JOIN permission tp ON tp.id = rp.permission_id
  JOIN role r ON r.id = rp.role_id AND r.code NOT IN ('ADMIN', 'MANAGER', 'AUDITOR')
  JOIN permission p ON (tp.code = 'trip.edit' AND p.code = 'report.trip_cost.view')
                    OR (tp.code = 'trip.view' AND p.code = 'report.notes_without_trip.view');

-- Stock by expiry (the Stock page per lot): every other role that sees the Stock page.
INSERT INTO role_permission (role_id, permission_id)
SELECT rp.role_id, p.id
  FROM role_permission rp
  JOIN permission sv ON sv.id = rp.permission_id AND sv.code = 'stock.view'
  JOIN role r ON r.id = rp.role_id AND r.code NOT IN ('ADMIN', 'MANAGER', 'AUDITOR')
  JOIN permission p ON p.code = 'report.stock_by_expiry.view';

-- An order's activity: every other role that sees orders, at first.
INSERT INTO role_permission (role_id, permission_id)
SELECT rp.role_id, p.id
  FROM role_permission rp
  JOIN permission ov ON ov.id = rp.permission_id AND ov.code = 'draft.out.view'
  JOIN role r ON r.id = rp.role_id AND r.code <> 'ADMIN'
  JOIN permission p ON p.code = 'draft.out.activity';

-- An item's stock in a warehouse: every other role that sees the Stock page, at first.
INSERT INTO role_permission (role_id, permission_id)
SELECT rp.role_id, p.id
  FROM role_permission rp
  JOIN permission sv ON sv.id = rp.permission_id AND sv.code = 'stock.view'
  JOIN role r ON r.id = rp.role_id AND r.code <> 'ADMIN'
  JOIN permission p ON p.code = 'stock.item.view';

-- Each type's list: every role that sees stock (stock.view) at first.
INSERT INTO role_permission (role_id, permission_id)
SELECT rp.role_id, p.id
  FROM role_permission rp
  JOIN permission sv ON sv.id = rp.permission_id AND sv.code = 'stock.view'
  JOIN role r ON r.id = rp.role_id AND r.code <> 'ADMIN'
  CROSS JOIN permission p
 WHERE p.code IN ('stock.in.view', 'stock.out.view', 'stock.transfer.view',
                  'stock.adjustment.view', 'stock.damage.view', 'stock.opening.view');


-- ============================================================================
-- SUPABASE LOCKDOWN
-- Supabase publishes every table in the "public" schema through its Data API
-- (PostgREST) to anyone holding the project's anon key. This app does NOT use
-- that API:  talks to Postgres directly as the table owner, and table
-- owners bypass row-level security. Enabling RLS with no policies therefore
-- blocks the Data API completely while leaving Laravel unaffected.
-- Primary control: turn the Data API off in the Supabase dashboard as well.
-- This covers every table above, Laravel's own included. Any table added
-- later must also get RLS enabled; a test in the Laravel suite checks this.
-- ============================================================================

DO $$
DECLARE
    t RECORD;
BEGIN
    FOR t IN SELECT tablename FROM pg_tables WHERE schemaname = 'public' LOOP
        EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', t.tablename);
    END LOOP;
END $$;
