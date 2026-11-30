<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Purchase corrections: admins edit or delete purchase lines, and the stock change is recorded
 * as new purchase_correction ledger rows (stock_movements stays append-only).
 *
 * - stock_movements_movement_type_check gains 'purchase_correction'
 * - purchases gains deleted_at / deleted_by / delete_reason (a deleted purchase is kept, flagged)
 * - purchase_items gets an admin DELETE policy (without one, a delete silently affects 0 rows)
 * - new tenant table purchase_adjustments: the audit trail of every correction
 *
 * Preflight-before-change: up() and down() check everything they depend on before the first
 * statement, and run in one transaction.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    /** The list from 2026_07_08_090000. */
    private const MOVEMENT_TYPES = [
        'purchase', 'distribution_out', 'distribution_in', 'distribution_revert',
        'distribution_cancel', 'sale', 'sale_revert', 'adjustment',
    ];

    private const NEW_MOVEMENT_TYPE = 'purchase_correction';

    private const ACTIONS = ['edit_line', 'add_line', 'delete_line', 'delete_purchase'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertUpPreflight($db);

            $this->setMovementTypes($db, [...self::MOVEMENT_TYPES, self::NEW_MOVEMENT_TYPE]);

            // ── purchases: soft-delete columns ───────────────────────────────
            $db->statement('ALTER TABLE purchases ADD COLUMN deleted_at timestamptz NULL');
            $db->statement('ALTER TABLE purchases ADD COLUMN deleted_by bigint NULL');
            $db->statement('ALTER TABLE purchases ADD COLUMN delete_reason text NULL');
            $db->statement('ALTER TABLE purchases ADD CONSTRAINT purchases_deleted_by_foreign FOREIGN KEY (deleted_by, business_id) REFERENCES users(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX purchases_deleted_by_index ON purchases (deleted_by)');

            // ── purchase_items: admins may delete a line ─────────────────────
            $db->statement("CREATE POLICY purchase_items_delete ON purchase_items FOR DELETE
                USING (current_setting('app.role', true) = 'admin')");

            // ── purchase_adjustments: tenant table ───────────────────────────
            $expr = self::CURRENT_BUSINESS;
            $actions = $this->quotedList(self::ACTIONS);

            $db->statement("
                CREATE TABLE purchase_adjustments (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    purchase_id bigint NOT NULL,
                    purchase_item_id bigint NULL,
                    action varchar(30) NOT NULL,
                    old jsonb NULL,
                    new jsonb NULL,
                    allocations jsonb NULL,
                    reason text NOT NULL,
                    performed_by bigint NOT NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT purchase_adjustments_action_check CHECK (action::text = ANY (ARRAY[{$actions}])),
                    CONSTRAINT purchase_adjustments_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT purchase_adjustments_purchase_id_foreign FOREIGN KEY (purchase_id, business_id) REFERENCES purchases(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT purchase_adjustments_performed_by_foreign FOREIGN KEY (performed_by, business_id) REFERENCES users(id, business_id) ON DELETE RESTRICT
                )
            ");
            // purchase_item_id has no FK on purpose: the audit row outlives a deleted line.
            $db->statement('CREATE INDEX purchase_adjustments_business_id_index ON purchase_adjustments (business_id)');
            $db->statement('CREATE INDEX purchase_adjustments_purchase_id_index ON purchase_adjustments (purchase_id)');
            $db->statement('CREATE INDEX purchase_adjustments_purchase_item_id_index ON purchase_adjustments (purchase_item_id)');
            $db->statement('CREATE INDEX purchase_adjustments_performed_by_index ON purchase_adjustments (performed_by)');

            $db->statement('ALTER TABLE purchase_adjustments ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE purchase_adjustments FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON purchase_adjustments AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            $db->statement("CREATE POLICY purchase_adjustments_select ON purchase_adjustments FOR SELECT
                USING (current_setting('app.role', true) = 'admin')");
            $db->statement("CREATE POLICY purchase_adjustments_insert ON purchase_adjustments FOR INSERT
                WITH CHECK (current_setting('app.role', true) = 'admin')");

            // Same grants db:bootstrap gives every table (its default privileges also cover this one).
            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON purchase_adjustments TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE purchase_adjustments_id_seq TO {$role}");
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertDownPreflight($db);

            $db->statement('DROP TABLE purchase_adjustments');
            $db->statement('DROP POLICY IF EXISTS purchase_items_delete ON purchase_items');

            $db->statement('ALTER TABLE purchases DROP CONSTRAINT IF EXISTS purchases_deleted_by_foreign');
            $db->statement('DROP INDEX IF EXISTS purchases_deleted_by_index');
            $db->statement('ALTER TABLE purchases DROP COLUMN delete_reason');
            $db->statement('ALTER TABLE purchases DROP COLUMN deleted_by');
            $db->statement('ALTER TABLE purchases DROP COLUMN deleted_at');

            $this->setMovementTypes($db, self::MOVEMENT_TYPES);
        });
    }

    /** Refuse to change anything unless the schema is exactly what this migration expects. */
    private function assertUpPreflight(Connection $db): void
    {
        $problems = [];

        $expected = $this->movementTypeCheckDef(self::MOVEMENT_TYPES);
        $live = $this->liveMovementTypeCheckDef($db);
        if ($live !== $expected) {
            $problems[] = "stock_movements_movement_type_check: expected [{$expected}], found [".($live ?? 'missing').']';
        }

        foreach (['deleted_at', 'deleted_by', 'delete_reason'] as $column) {
            if ($db->getSchemaBuilder()->hasColumn('purchases', $column)) {
                $problems[] = "purchases.{$column} already exists.";
            }
        }

        if ($db->selectOne("SELECT 1 AS x FROM pg_policies WHERE schemaname = 'public' AND tablename = 'purchase_items' AND cmd = 'DELETE'")) {
            $problems[] = 'purchase_items already has a DELETE policy.';
        }

        if ($db->selectOne("SELECT to_regclass('public.purchase_adjustments') AS r")->r !== null) {
            $problems[] = 'purchase_adjustments already exists.';
        }

        foreach (['purchases_id_business_id_unique' => 'purchases', 'users_id_business_id_unique' => 'users'] as $name => $table) {
            if (! $db->selectOne("SELECT 1 AS x FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass", [$name, "public.{$table}"])) {
                $problems[] = "Expected unique constraint {$name} on {$table}; none found.";
            }
        }

        $this->stopIf($problems, 'up');
    }

    /** Refuse to roll back while that would lose correction data. */
    private function assertDownPreflight(Connection $db): void
    {
        $problems = [];

        $movements = $db->table('stock_movements')->where('movement_type', self::NEW_MOVEMENT_TYPE)->count();
        if ($movements > 0) {
            $problems[] = "{$movements} stock movement(s) of type ".self::NEW_MOVEMENT_TYPE.' exist.';
        }

        $deleted = $db->table('purchases')->whereNotNull('deleted_at')->count();
        if ($deleted > 0) {
            $problems[] = "{$deleted} purchase(s) are marked deleted.";
        }

        $adjustments = $db->table('purchase_adjustments')->count();
        if ($adjustments > 0) {
            $problems[] = "{$adjustments} purchase adjustment(s) exist.";
        }

        $this->stopIf($problems, 'down');
    }

    private function stopIf(array $problems, string $direction): void
    {
        if ($problems !== []) {
            throw new RuntimeException("Purchase corrections migration ({$direction}) stopped before any change. ".implode(' ', $problems));
        }
    }

    private function setMovementTypes(Connection $db, array $types): void
    {
        $db->statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_movement_type_check');
        $db->statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_movement_type_check '.$this->movementTypeCheckDef($types));
    }

    /** Written in the form pg_get_constraintdef() returns, so the preflight can compare exactly. */
    private function movementTypeCheckDef(array $types): string
    {
        return 'CHECK (((movement_type)::text = ANY (ARRAY['.$this->quotedList($types).'])))';
    }

    private function liveMovementTypeCheckDef(Connection $db): ?string
    {
        return $db->selectOne("
            SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint
            WHERE conname = 'stock_movements_movement_type_check' AND conrelid = 'public.stock_movements'::regclass
        ")?->def;
    }

    private function quotedList(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }
};
