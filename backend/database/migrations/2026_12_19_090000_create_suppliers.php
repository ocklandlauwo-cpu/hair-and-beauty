<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Suppliers (retail and stationery): name, contact number, location, active. Picked on the
 * purchase form; purchases.supplier_id links the purchase, and purchases.supplier_name keeps the
 * name as it was (old purchases and reports are unchanged).
 *
 * Every base role reads suppliers (the purchase form's list); writes need suppliers.manage
 * (admin base, checked in the app). Additive. One transaction with a 10-second lock_timeout.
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
            if ($db->selectOne('SELECT to_regclass(?) AS r', ['public.suppliers'])->r !== null) {
                throw new RuntimeException('Suppliers migration (up) stopped before any change. suppliers already exists.');
            }
            $expr = self::CURRENT_BUSINESS;
            $anyBase = "current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text, 'seller'::text])";
            $admin = "current_setting('app.role', true) = 'admin'";
            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';

            $db->statement("
                CREATE TABLE suppliers (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    name varchar(150) NOT NULL,
                    contact_phone varchar(30) NULL,
                    location varchar(150) NULL,
                    is_active boolean NOT NULL DEFAULT true,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT suppliers_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT suppliers_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id)
                )
            ");
            // One supplier per name in a business, whatever the letter case.
            $db->statement('CREATE UNIQUE INDEX suppliers_business_name_unique ON suppliers (business_id, lower(name))');
            $db->statement('ALTER TABLE suppliers ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE suppliers FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON suppliers AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            $db->statement("CREATE POLICY suppliers_select ON suppliers FOR SELECT USING ({$anyBase})");
            $db->statement("CREATE POLICY suppliers_insert ON suppliers FOR INSERT WITH CHECK ({$admin})");
            $db->statement("CREATE POLICY suppliers_update ON suppliers FOR UPDATE USING ({$admin})");
            $db->statement("CREATE POLICY suppliers_delete ON suppliers FOR DELETE USING ({$admin})");
            $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON suppliers TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE suppliers_id_seq TO {$role}");

            $db->statement('ALTER TABLE purchases ADD COLUMN supplier_id bigint NULL');
            $db->statement('ALTER TABLE purchases ADD CONSTRAINT purchases_supplier_id_foreign FOREIGN KEY (supplier_id, business_id) REFERENCES suppliers(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX purchases_supplier_id_index ON purchases (supplier_id)');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('ALTER TABLE purchases DROP CONSTRAINT purchases_supplier_id_foreign');
            $db->statement('DROP INDEX purchases_supplier_id_index');
            $db->statement('ALTER TABLE purchases DROP COLUMN supplier_id');
            $db->statement('DROP TABLE suppliers');
        });
    }
};
