<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Project 4: the built-in roles get their default permissions.
 *
 * - Every built-in Store Keeper and Seller stores the defaults (what that base role can do today);
 *   the built-in Administrator stays [] (Permissions treats it as every key).
 * - users_resolve_role() (2026_12_02_090000) is replaced so the built-ins it creates on demand
 *   for a new business carry the same defaults. Nothing else in the function changes.
 *
 * The defaults are a snapshot of App\Support\Permissions::DEFAULTS at the time of writing, kept as
 * literals so this migration does not change when the catalogue does.
 *
 * Preflight-before-change: up() and down() check everything first, and run in one transaction.
 * down() puts back the 090000 function and [] on the built-ins.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    /** [base_role => [name, permissions JSON]] of the built-in roles. */
    private const BUILTINS = [
        'admin' => ['Administrator', '[]'],
        'store_keeper' => ['Store Keeper', '["sales.view_all","purchases.view","purchases.record","stock.view","distributions.create","distributions.revert","batches.manage","expenses.record","expenses.view_all","reports.pnl","reports.download","attendance.clock","attendance.view_all"]'],
        'seller' => ['Seller', '["sales.record","sales.discount","sales.price_override","stock.view","distributions.confirm","clients.create","expenses.record","reconciliations.submit","reports.pnl","attendance.clock","saloon.record"]'],
    ];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertPreflight($db, 'up', fn (string $base) => '[]');

            foreach (self::BUILTINS as $base => [, $json]) {
                $db->update(
                    "UPDATE roles SET permissions = ?::jsonb, updated_at = now() WHERE is_builtin AND base_role = ? AND permissions <> ?::jsonb",
                    [$json, $base, $json],
                );
            }

            $values = [];
            foreach (self::BUILTINS as $base => [$name, $json]) {
                $values[] = "('{$base}', '{$name}', '{$json}'::jsonb)";
            }
            $db->statement($this->functionSql(
                'v.permissions',
                'VALUES '.implode(', ', $values).') AS v(base_role, name, permissions)',
            ));
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertPreflight($db, 'down', fn (string $base) => self::BUILTINS[$base][1]);

            $db->update("UPDATE roles SET permissions = '[]'::jsonb, updated_at = now() WHERE is_builtin AND permissions <> '[]'::jsonb");

            // The 090000 function, as it was.
            $values = [];
            foreach (self::BUILTINS as $base => [$name]) {
                $values[] = "('{$base}', '{$name}')";
            }
            $db->statement($this->functionSql(
                "'[]'::jsonb",
                'VALUES '.implode(', ', $values).') AS v(base_role, name)',
            ));
        });
    }

    /** Stops before any change unless the function exists and every built-in holds $expected(base). */
    private function assertPreflight(Connection $db, string $direction, callable $expected): void
    {
        $problems = [];

        if (! $db->selectOne("SELECT 1 AS x FROM pg_proc WHERE proname = 'users_resolve_role' AND pronamespace = 'public'::regnamespace")) {
            $problems[] = 'function users_resolve_role() is missing.';
        }

        foreach (self::BUILTINS as $base => $_) {
            $want = $expected($base);
            // up() also accepts a built-in that already holds its defaults (it then leaves it alone).
            $accepted = array_unique([$want, self::BUILTINS[$base][1]]);
            $query = $db->table('roles')->where('is_builtin', true)->where('base_role', $base);
            foreach ($direction === 'up' ? $accepted : [$want] as $json) {
                $query->whereRaw('permissions <> ?::jsonb', [$json]);
            }
            $edited = $query->orderBy('business_id')->pluck('business_id')->all();
            if ($edited !== []) {
                $problems[] = "built-in {$base} roles of business(es) ".implode(', ', $edited).' hold permissions other than '.$want.' (edited?).';
            }
        }

        if ($problems !== []) {
            throw new RuntimeException("Seed built-in role permissions migration ({$direction}) stopped before any change. ".implode(' ', $problems));
        }
    }

    /** users_resolve_role() with the given permissions expression and VALUES list for the built-ins it creates. */
    private function functionSql(string $permissionsExpr, string $values): string
    {
        return "
            CREATE OR REPLACE FUNCTION users_resolve_role() RETURNS trigger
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
                    SELECT NEW.business_id, v.name, v.base_role, {$permissionsExpr}, true, now(), now()
                    FROM ({$values}
                    WHERE v.base_role = NEW.role
                    ON CONFLICT DO NOTHING;

                    SELECT id INTO NEW.role_id FROM roles
                    WHERE business_id = NEW.business_id AND base_role = NEW.role AND is_builtin;
                ELSE
                    SELECT base_role INTO v_base FROM roles WHERE id = NEW.role_id AND business_id = NEW.business_id;
                    IF FOUND AND v_base <> NEW.role THEN
                        RAISE EXCEPTION 'users.role (%) must match the base role of its role_id', NEW.role
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                RETURN NEW;
            END
            \$fn\$
        ";
    }
};
