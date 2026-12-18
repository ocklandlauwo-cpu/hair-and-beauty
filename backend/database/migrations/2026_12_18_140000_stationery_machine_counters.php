<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery Phase 2, stage P2-2: daily machine counter readings.
 *
 * - services: an optional machine (asset), counter (bw / colour) and clicks per charged unit, so
 *   paid pages can be compared with what the machine's counter says.
 * - machine_readings: one per machine, counter and day. Opening and closing (closing may come
 *   later in the day), internal-use pages, a note; reviewed readings keep a frozen snapshot.
 * - machine_reading_edits: append-only history of every correction (who, when, before, after),
 *   so a changed reading stays visible to the owner.
 * - roles: the built-in Seller of every existing stationery business gets counters.record
 *   (new businesses take it from Permissions::TYPE_DEFAULTS).
 * - assets: every base role may read rows (a seller records readings for the shop's machines);
 *   the app never sends costs to non-admins. Writes stay admin only.
 *
 * Additive. One transaction with a 10-second lock_timeout; stops before any change if the table exists.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne('SELECT to_regclass(?) AS r', ['public.machine_readings'])->r !== null) {
                throw new RuntimeException('Machine counters migration (up) stopped before any change. machine_readings already exists.');
            }
            $expr = self::CURRENT_BUSINESS;
            $anyBase = "current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text, 'seller'::text])";
            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';

            $db->statement('ALTER TABLE services ADD COLUMN asset_id bigint NULL');
            $db->statement('ALTER TABLE services ADD COLUMN counter varchar(6) NULL');
            $db->statement('ALTER TABLE services ADD COLUMN clicks_per_unit integer NOT NULL DEFAULT 1');
            $db->statement("ALTER TABLE services ADD CONSTRAINT services_counter_check CHECK (
                (asset_id IS NULL AND counter IS NULL) OR (asset_id IS NOT NULL AND counter::text = ANY (ARRAY['bw'::text, 'colour'::text])))");
            $db->statement('ALTER TABLE services ADD CONSTRAINT services_clicks_check CHECK (clicks_per_unit BETWEEN 1 AND 1000)');
            $db->statement('ALTER TABLE services ADD CONSTRAINT services_asset_id_foreign FOREIGN KEY (asset_id, business_id) REFERENCES assets(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX services_asset_id_index ON services (asset_id)');

            $db->statement("CREATE POLICY assets_select_any_base ON assets FOR SELECT USING ({$anyBase})");

            $user = fn (string $col, string $onDelete) => "CONSTRAINT machine_readings_{$col}_foreign FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE {$onDelete}";
            $db->statement("
                CREATE TABLE machine_readings (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    asset_id bigint NOT NULL,
                    reading_date date NOT NULL,
                    counter varchar(6) NOT NULL,
                    opening bigint NOT NULL,
                    closing bigint NULL,
                    internal_use integer NOT NULL DEFAULT 0,
                    meter_reset boolean NOT NULL DEFAULT false,
                    note varchar(255) NULL,
                    recorded_by bigint NOT NULL,
                    reviewed_by bigint NULL,
                    reviewed_at timestamp(0) without time zone NULL,
                    review_note varchar(255) NULL,
                    reviewed_figures jsonb NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT machine_readings_counter_check CHECK (counter::text = ANY (ARRAY['bw'::text, 'colour'::text])),
                    CONSTRAINT machine_readings_values_check CHECK (opening >= 0 AND (closing IS NULL OR closing >= opening) AND internal_use >= 0),
                    CONSTRAINT machine_readings_review_check CHECK ((reviewed_at IS NULL) = (reviewed_by IS NULL) AND (reviewed_at IS NULL) = (reviewed_figures IS NULL)),
                    CONSTRAINT machine_readings_day_unique UNIQUE (asset_id, reading_date, counter),
                    CONSTRAINT machine_readings_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT machine_readings_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT machine_readings_asset_id_foreign FOREIGN KEY (asset_id, business_id) REFERENCES assets(id, business_id) ON DELETE RESTRICT,
                    {$user('recorded_by', 'RESTRICT')},
                    {$user('reviewed_by', 'SET NULL (reviewed_by)')}
                )
            ");
            $db->statement('CREATE INDEX machine_readings_date_index ON machine_readings (business_id, reading_date)');
            $db->statement('ALTER TABLE machine_readings ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE machine_readings FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON machine_readings AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            // Every base records readings; the app limits sellers to their shop's machines and locks reviewed readings.
            $db->statement("CREATE POLICY machine_readings_select ON machine_readings FOR SELECT USING ({$anyBase})");
            $db->statement("CREATE POLICY machine_readings_insert ON machine_readings FOR INSERT WITH CHECK ({$anyBase})");
            $db->statement("CREATE POLICY machine_readings_update ON machine_readings FOR UPDATE USING ({$anyBase})");
            $db->statement("GRANT SELECT, INSERT, UPDATE ON machine_readings TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE machine_readings_id_seq TO {$role}");

            $db->statement("
                CREATE TABLE machine_reading_edits (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    machine_reading_id bigint NOT NULL,
                    changed_by bigint NOT NULL,
                    before jsonb NOT NULL,
                    after jsonb NOT NULL,
                    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT machine_reading_edits_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT machine_reading_edits_reading_foreign FOREIGN KEY (machine_reading_id, business_id) REFERENCES machine_readings(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT machine_reading_edits_changed_by_foreign FOREIGN KEY (changed_by, business_id) REFERENCES users(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX machine_reading_edits_reading_index ON machine_reading_edits (machine_reading_id)');
            $db->statement('CREATE TRIGGER trg_machine_reading_edits_immutable BEFORE DELETE OR UPDATE ON machine_reading_edits FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_update()');
            $db->statement('ALTER TABLE machine_reading_edits ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE machine_reading_edits FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON machine_reading_edits AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            $db->statement("CREATE POLICY machine_reading_edits_select ON machine_reading_edits FOR SELECT USING ({$anyBase})");
            $db->statement("CREATE POLICY machine_reading_edits_insert ON machine_reading_edits FOR INSERT WITH CHECK ({$anyBase})");
            $db->statement("GRANT SELECT, INSERT ON machine_reading_edits TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE machine_reading_edits_id_seq TO {$role}");

            // Sellers record readings: existing stationery built-in Sellers get the key (RLS lifted for this statement only).
            $db->statement('ALTER TABLE roles NO FORCE ROW LEVEL SECURITY');
            $db->statement("UPDATE roles SET permissions = permissions || '[\"counters.record\"]'::jsonb, updated_at = now()
                WHERE is_builtin AND base_role = 'seller' AND NOT permissions @> '[\"counters.record\"]'::jsonb
                AND business_id IN (SELECT id FROM businesses WHERE business_type = 'stationery')");
            $db->statement('ALTER TABLE roles FORCE ROW LEVEL SECURITY');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('ALTER TABLE machine_readings NO FORCE ROW LEVEL SECURITY');
            $n = $db->table('machine_readings')->count();
            if ($n > 0) {
                throw new RuntimeException("Machine counters migration (down) stopped before any change. {$n} readings exist.");
            }
            $db->statement('DROP TABLE machine_reading_edits');
            $db->statement('DROP TABLE machine_readings');
            $db->statement('ALTER TABLE roles NO FORCE ROW LEVEL SECURITY');
            $db->statement("UPDATE roles SET permissions = permissions - 'counters.record' WHERE permissions @> '[\"counters.record\"]'::jsonb");
            $db->statement('ALTER TABLE roles FORCE ROW LEVEL SECURITY');
            $db->statement('DROP POLICY assets_select_any_base ON assets');
            $db->statement('ALTER TABLE services DROP CONSTRAINT services_asset_id_foreign');
            $db->statement('ALTER TABLE services DROP CONSTRAINT services_clicks_check');
            $db->statement('ALTER TABLE services DROP CONSTRAINT services_counter_check');
            $db->statement('DROP INDEX services_asset_id_index');
            foreach (['clicks_per_unit', 'counter', 'asset_id'] as $column) {
                $db->statement("ALTER TABLE services DROP COLUMN {$column}");
            }
        });
    }
};
