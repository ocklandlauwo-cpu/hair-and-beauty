<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Project 4, schema: per-business roles and payment methods.
 *
 * - The unused spatie `roles` table (3 global rows, never assigned) is renamed to `spatie_roles`
 *   so the name is free for the tenant table; config/permission.php points at the new name.
 * - roles: tenant table, three built-ins per business (permissions filled in by a later migration).
 * - users.role_id: composite FK to roles(id, business_id), backfilled from users.role, required
 *   for every user except the super_admin. The base role (users.role) stays as it is: RLS reads it.
 *   A trigger fills role_id from the business's built-in role when a writer leaves it out, and
 *   rejects a role_id whose base role differs from users.role.
 * - payment_methods: tenant table seeded with today's five; sales_payment_method_check is dropped
 *   (validation takes over).
 *
 * Preflight-before-change: up() and down() check everything they depend on before the first
 * statement, and run in one transaction.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const USER_ROLES = ['admin', 'store_keeper', 'seller', 'super_admin'];

    /** [base_role => name] of the built-in roles. */
    private const BUILTIN_ROLES = ['admin' => 'Administrator', 'store_keeper' => 'Store Keeper', 'seller' => 'Seller'];

    /** [code, name, type] in display order. */
    private const PAYMENT_METHODS = [
        ['nmb', 'NMB Bank', 'bank'],
        ['airtel', 'Airtel Money', 'mobile_money'],
        ['vodacom', 'Vodacom M-Pesa', 'mobile_money'],
        ['tigo', 'Tigo Pesa', 'mobile_money'],
        ['cash', 'Cash', 'cash'],
    ];

    private const PAYMENT_TYPES = ['mobile_money', 'bank', 'cash'];

    private const SPATIE_MARKER = 'renamed from roles by 2026_12_02_090000_roles_and_payment_methods';

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $renameSpatie = $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;
            $app = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';

            // ── spatie roles: free the name ──────────────────────────────────
            if ($renameSpatie) {
                $db->statement('ALTER TABLE roles RENAME TO spatie_roles');
                $db->statement('ALTER SEQUENCE roles_id_seq RENAME TO spatie_roles_id_seq');
                foreach ($db->select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'spatie_roles'") as $idx) {
                    $db->statement('ALTER INDEX "'.$idx->indexname.'" RENAME TO "spatie_'.$idx->indexname.'"');
                }
                $db->statement("COMMENT ON TABLE spatie_roles IS '".self::SPATIE_MARKER."'");
            }

            // ── roles ────────────────────────────────────────────────────────
            $bases = $this->quotedList(array_keys(self::BUILTIN_ROLES));
            $db->statement("
                CREATE TABLE roles (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    name varchar(60) NOT NULL,
                    base_role varchar(20) NOT NULL,
                    permissions jsonb NOT NULL DEFAULT '[]'::jsonb,
                    is_builtin boolean NOT NULL DEFAULT false,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT roles_base_role_check CHECK (base_role::text = ANY (ARRAY[{$bases}])),
                    CONSTRAINT roles_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT roles_id_business_id_unique UNIQUE (id, business_id)
                )
            ");
            $db->statement('CREATE INDEX roles_business_id_index ON roles (business_id)');
            $db->statement('CREATE UNIQUE INDEX roles_business_name_unique ON roles (business_id, lower(name))');
            $db->statement('CREATE UNIQUE INDEX roles_business_builtin_base_unique ON roles (business_id, base_role) WHERE is_builtin');
            $this->secureTenantTable($db, 'roles', $expr, $app);

            // Three built-ins for every business (permissions are filled in by a later migration).
            $db->statement("
                INSERT INTO roles (business_id, name, base_role, permissions, is_builtin, created_at, updated_at)
                SELECT b.id, v.name, v.base_role, '[]'::jsonb, true, now(), now()
                FROM businesses b CROSS JOIN (VALUES {$this->builtinValues()}) AS v(base_role, name)
            ");

            // ── users.role_id ────────────────────────────────────────────────
            $db->statement('ALTER TABLE users ADD COLUMN role_id bigint NULL');
            $db->statement('ALTER TABLE users ADD CONSTRAINT users_role_id_foreign FOREIGN KEY (role_id, business_id) REFERENCES roles(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX users_role_id_index ON users (role_id)');
            $db->statement('
                UPDATE users u SET role_id = r.id
                FROM roles r
                WHERE r.business_id = u.business_id AND r.is_builtin AND r.base_role = u.role
            ');
            $db->statement("ALTER TABLE users ADD CONSTRAINT users_role_id_required_check CHECK (role = 'super_admin' OR role_id IS NOT NULL)");

            $db->statement("
                CREATE FUNCTION users_resolve_role() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$fn\$
                DECLARE
                    v_base text;
                BEGIN
                    IF NEW.role = 'super_admin' OR NEW.business_id IS NULL THEN
                        RETURN NEW;
                    END IF;

                    -- A changed base role with an untouched role_id means: use the new base role's built-in.
                    IF TG_OP = 'UPDATE' AND NEW.role <> OLD.role AND NEW.role_id IS NOT DISTINCT FROM OLD.role_id THEN
                        NEW.role_id := NULL;
                    END IF;

                    IF NEW.role_id IS NULL THEN
                        INSERT INTO roles (business_id, name, base_role, permissions, is_builtin, created_at, updated_at)
                        SELECT NEW.business_id, v.name, v.base_role, '[]'::jsonb, true, now(), now()
                        FROM (VALUES {$this->builtinValues()}) AS v(base_role, name)
                        WHERE v.base_role = NEW.role
                        ON CONFLICT DO NOTHING;

                        SELECT id INTO NEW.role_id FROM roles
                        WHERE business_id = NEW.business_id AND base_role = NEW.role AND is_builtin;
                    ELSE
                        SELECT base_role INTO v_base FROM roles WHERE id = NEW.role_id AND business_id = NEW.business_id;
                        IF FOUND AND v_base <> NEW.role THEN
                            RAISE EXCEPTION 'users.role (%) must match the base role (%) of its role_id', NEW.role, v_base
                                USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;

                    RETURN NEW;
                END
                \$fn\$
            ");
            $db->statement('
                CREATE TRIGGER users_resolve_role BEFORE INSERT OR UPDATE OF role, role_id, business_id ON users
                FOR EACH ROW EXECUTE FUNCTION users_resolve_role()
            ');

            // ── payment_methods ──────────────────────────────────────────────
            $types = $this->quotedList(self::PAYMENT_TYPES);
            $db->statement("
                CREATE TABLE payment_methods (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    code varchar(30) NOT NULL,
                    name varchar(60) NOT NULL,
                    type varchar(20) NOT NULL,
                    is_active boolean NOT NULL DEFAULT true,
                    sort_order integer NOT NULL DEFAULT 0,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT payment_methods_type_check CHECK (type::text = ANY (ARRAY[{$types}])),
                    CONSTRAINT payment_methods_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT payment_methods_business_code_unique UNIQUE (business_id, code)
                )
            ");
            $db->statement('CREATE INDEX payment_methods_business_id_index ON payment_methods (business_id)');
            $this->secureTenantTable($db, 'payment_methods', $expr, $app);

            $rows = [];
            foreach (self::PAYMENT_METHODS as $i => [$code, $name, $type]) {
                $rows[] = "('{$code}', '{$name}', '{$type}', ".($i + 1).')';
            }
            $db->statement('
                INSERT INTO payment_methods (business_id, code, name, type, is_active, sort_order, created_at, updated_at)
                SELECT b.id, v.code, v.name, v.type, true, v.sort_order, now(), now()
                FROM businesses b CROSS JOIN (VALUES '.implode(', ', $rows).') AS v(code, name, type, sort_order)
            ');

            // Validation against payment_methods replaces the fixed list.
            $db->statement('ALTER TABLE sales DROP CONSTRAINT sales_payment_method_check');
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $restoreSpatie = $this->assertDownPreflight($db);

            $codes = $this->quotedList(array_column(self::PAYMENT_METHODS, 0), 'character varying');
            $db->statement("ALTER TABLE sales ADD CONSTRAINT sales_payment_method_check CHECK (((payment_method)::text = ANY ((ARRAY[{$codes}])::text[])))");

            $db->statement('DROP TABLE payment_methods');

            $db->statement('DROP TRIGGER users_resolve_role ON users');
            $db->statement('DROP FUNCTION users_resolve_role()');
            $db->statement('ALTER TABLE users DROP CONSTRAINT users_role_id_required_check');
            $db->statement('ALTER TABLE users DROP CONSTRAINT users_role_id_foreign');
            $db->statement('DROP INDEX users_role_id_index');
            $db->statement('ALTER TABLE users DROP COLUMN role_id');

            $db->statement('DROP TABLE roles');

            if ($restoreSpatie) {
                $db->statement('COMMENT ON TABLE spatie_roles IS NULL');
                foreach ($db->select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'spatie_roles'") as $idx) {
                    $db->statement('ALTER INDEX "'.$idx->indexname.'" RENAME TO "'.preg_replace('/^spatie_/', '', $idx->indexname).'"');
                }
                $db->statement('ALTER SEQUENCE spatie_roles_id_seq RENAME TO roles_id_seq');
                $db->statement('ALTER TABLE spatie_roles RENAME TO roles');
            }
        });
    }

    /** Returns whether the spatie roles table has to be renamed. */
    private function assertUpPreflight(Connection $db): bool
    {
        $problems = [];

        $badRoles = $db->table('users')->whereNotIn('role', self::USER_ROLES)->distinct()->pluck('role')->all();
        if ($badRoles !== []) {
            $problems[] = 'users have roles outside '.implode(', ', self::USER_ROLES).': '.implode(', ', $badRoles).'.';
        }

        $badCodes = $db->table('sales')->whereNotIn('payment_method', array_column(self::PAYMENT_METHODS, 0))->distinct()->pluck('payment_method')->all();
        if ($badCodes !== []) {
            $problems[] = 'sales use payment methods outside the five seeded codes: '.implode(', ', $badCodes).'.';
        }

        if ($this->tableExists($db, 'payment_methods')) {
            $problems[] = 'payment_methods already exists.';
        }
        if ($db->getSchemaBuilder()->hasColumn('users', 'role_id')) {
            $problems[] = 'users.role_id already exists.';
        }
        if (! $db->selectOne("SELECT 1 AS x FROM pg_constraint WHERE conname = 'sales_payment_method_check' AND conrelid = 'public.sales'::regclass")) {
            $problems[] = 'sales_payment_method_check is missing.';
        }
        if (! $db->selectOne("SELECT 1 AS x FROM pg_constraint WHERE conname = 'users_id_business_id_unique' AND conrelid = 'public.users'::regclass")) {
            $problems[] = 'users_id_business_id_unique is missing.';
        }

        $renameSpatie = false;
        if ($this->tableExists($db, 'roles')) {
            if ($db->getSchemaBuilder()->hasColumn('roles', 'business_id')) {
                $problems[] = 'roles is already a tenant table.';
            } elseif ($this->tableExists($db, 'spatie_roles')) {
                $problems[] = 'both roles and spatie_roles exist.';
            } else {
                $renameSpatie = true;
                if (! $db->selectOne("SELECT 1 AS x FROM pg_class WHERE relkind = 'S' AND relname = 'roles_id_seq' AND relnamespace = 'public'::regnamespace")) {
                    $problems[] = 'sequence roles_id_seq is missing.';
                }
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Roles and payment methods migration (up) stopped before any change. '.implode(' ', $problems));
        }

        return $renameSpatie;
    }

    /** Returns whether the spatie table was renamed by up() and has to be renamed back. */
    private function assertDownPreflight(Connection $db): bool
    {
        $problems = [];

        $custom = $db->table('roles')->where('is_builtin', false)->count();
        if ($custom > 0) {
            $problems[] = "{$custom} custom role(s) exist.";
        }

        $badCodes = $db->table('sales')->whereNotIn('payment_method', array_column(self::PAYMENT_METHODS, 0))->distinct()->pluck('payment_method')->all();
        if ($badCodes !== []) {
            $problems[] = 'sales use payment methods outside the original five: '.implode(', ', $badCodes).'.';
        }

        $restoreSpatie = false;
        if ($this->tableExists($db, 'spatie_roles')) {
            $comment = $db->selectOne("SELECT obj_description('public.spatie_roles'::regclass, 'pg_class') AS c")->c;
            $restoreSpatie = $comment === self::SPATIE_MARKER;
        }

        if ($problems !== []) {
            throw new RuntimeException('Roles and payment methods migration (down) stopped before any change. '.implode(' ', $problems));
        }

        return $restoreSpatie;
    }

    /** RLS, the business_isolation policy, admin-only writes, and the app role's grants. */
    private function secureTenantTable(Connection $db, string $table, string $expr, string $app): void
    {
        $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
        $db->statement("CREATE POLICY {$table}_select ON {$table} FOR SELECT
            USING (current_setting('app.role', true) IN ('admin', 'store_keeper', 'seller'))");
        $db->statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT
            WITH CHECK (current_setting('app.role', true) = 'admin')");
        $db->statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE
            USING (current_setting('app.role', true) = 'admin')");
        $db->statement("CREATE POLICY {$table}_delete ON {$table} FOR DELETE
            USING (current_setting('app.role', true) = 'admin')");

        // Same grants db:bootstrap gives every table (its default privileges also cover this one).
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$app}");
        $db->statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$app}");
    }

    private function builtinValues(): string
    {
        $rows = [];
        foreach (self::BUILTIN_ROLES as $base => $name) {
            $rows[] = "('{$base}', '{$name}')";
        }

        return implode(', ', $rows);
    }

    private function tableExists(Connection $db, string $table): bool
    {
        return $db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null;
    }

    private function quotedList(array $values, string $cast = 'text'): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::{$cast}", $values));
    }
};
