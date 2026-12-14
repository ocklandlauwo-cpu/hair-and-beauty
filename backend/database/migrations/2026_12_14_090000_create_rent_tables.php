<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V2 rent tables: rental_agreements (one per assignment), rental_terms (rent history),
 * rental_corrections (audit of corrections) and rent_payments. All are tenant tables.
 *
 * Composite FKs carry business_id. Deleting a user never deletes rent history (SET NULL on the
 * column only). Agreements, assignments and drivers with history cannot be deleted (RESTRICT).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const TABLES = ['rental_agreements', 'rental_terms', 'rental_corrections', 'rent_payments'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;

            $db->statement("
                CREATE TABLE rental_agreements (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_assignment_id bigint NOT NULL,
                    vehicle_id bigint NOT NULL,
                    driver_id bigint NOT NULL,
                    starts_on date NOT NULL,
                    ends_on date NULL,
                    status varchar(10) NOT NULL DEFAULT 'active',
                    deposit_amount numeric(18,2) NOT NULL DEFAULT 0,
                    notes text NULL,
                    created_by bigint NULL,
                    ended_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT rental_agreements_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rental_agreements_assignment_unique UNIQUE (business_id, vehicle_assignment_id),
                    CONSTRAINT rental_agreements_status_check CHECK (status::text = ANY (ARRAY['active'::text, 'ended'::text])),
                    CONSTRAINT rental_agreements_status_ends_on_check CHECK ((status = 'active') = (ends_on IS NULL)),
                    CONSTRAINT rental_agreements_dates_check CHECK (ends_on IS NULL OR ends_on >= starts_on),
                    CONSTRAINT rental_agreements_deposit_check CHECK (deposit_amount >= 0),
                    CONSTRAINT rental_agreements_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rental_agreements_assignment_foreign FOREIGN KEY (vehicle_assignment_id, business_id) REFERENCES vehicle_assignments(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_agreements_vehicle_id_foreign FOREIGN KEY (vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_agreements_driver_id_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_agreements_created_by_foreign FOREIGN KEY (created_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (created_by),
                    CONSTRAINT rental_agreements_ended_by_foreign FOREIGN KEY (ended_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (ended_by)
                )
            ");
            $db->statement('CREATE INDEX rental_agreements_business_id_index ON rental_agreements (business_id)');
            $db->statement('CREATE INDEX rental_agreements_business_status_index ON rental_agreements (business_id, status)');
            $db->statement('CREATE INDEX rental_agreements_driver_id_index ON rental_agreements (driver_id)');
            $db->statement('CREATE INDEX rental_agreements_vehicle_id_index ON rental_agreements (vehicle_id)');
            $db->statement('CREATE INDEX rental_agreements_created_by_index ON rental_agreements (created_by)');
            $db->statement('CREATE INDEX rental_agreements_ended_by_index ON rental_agreements (ended_by)');

            $db->statement("
                CREATE TABLE rental_terms (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    rental_agreement_id bigint NOT NULL,
                    effective_from date NOT NULL,
                    frequency varchar(10) NOT NULL,
                    amount numeric(18,2) NOT NULL,
                    due_weekday smallint NULL,
                    grace_days smallint NOT NULL DEFAULT 0,
                    created_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT rental_terms_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rental_terms_agreement_effective_unique UNIQUE (rental_agreement_id, effective_from),
                    CONSTRAINT rental_terms_frequency_check CHECK (frequency::text = ANY (ARRAY['daily'::text, 'weekly'::text])),
                    CONSTRAINT rental_terms_amount_check CHECK (amount > 0),
                    CONSTRAINT rental_terms_due_weekday_check CHECK ((frequency = 'weekly' AND due_weekday IS NOT NULL AND due_weekday BETWEEN 1 AND 7) OR (frequency = 'daily' AND due_weekday IS NULL)),
                    CONSTRAINT rental_terms_grace_days_check CHECK (grace_days BETWEEN 0 AND 30),
                    CONSTRAINT rental_terms_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rental_terms_agreement_foreign FOREIGN KEY (rental_agreement_id, business_id) REFERENCES rental_agreements(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_terms_created_by_foreign FOREIGN KEY (created_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (created_by)
                )
            ");
            $db->statement('CREATE INDEX rental_terms_business_id_index ON rental_terms (business_id)');
            $db->statement('CREATE INDEX rental_terms_created_by_index ON rental_terms (created_by)');

            $db->statement("
                CREATE TABLE rental_corrections (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    rental_agreement_id bigint NOT NULL,
                    rental_term_id bigint NULL,
                    field varchar(30) NOT NULL,
                    old_value text NULL,
                    new_value text NULL,
                    reason text NOT NULL,
                    corrected_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    CONSTRAINT rental_corrections_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rental_corrections_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rental_corrections_agreement_foreign FOREIGN KEY (rental_agreement_id, business_id) REFERENCES rental_agreements(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_corrections_term_foreign FOREIGN KEY (rental_term_id, business_id) REFERENCES rental_terms(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_corrections_corrected_by_foreign FOREIGN KEY (corrected_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (corrected_by)
                )
            ");
            $db->statement('CREATE INDEX rental_corrections_business_id_index ON rental_corrections (business_id)');
            $db->statement('CREATE INDEX rental_corrections_agreement_index ON rental_corrections (rental_agreement_id)');
            $db->statement('CREATE INDEX rental_corrections_term_index ON rental_corrections (rental_term_id)');
            $db->statement('CREATE INDEX rental_corrections_corrected_by_index ON rental_corrections (corrected_by)');

            $db->statement("
                CREATE TABLE rent_payments (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    rental_agreement_id bigint NOT NULL,
                    driver_id bigint NOT NULL,
                    amount numeric(18,2) NOT NULL,
                    paid_on date NOT NULL,
                    payment_method varchar(50) NOT NULL,
                    reference varchar(100) NULL,
                    notes text NULL,
                    recorded_by bigint NULL,
                    voided_at timestamp(0) without time zone NULL,
                    voided_by bigint NULL,
                    void_reason text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT rent_payments_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rent_payments_amount_check CHECK (amount > 0),
                    CONSTRAINT rent_payments_void_check CHECK ((voided_at IS NULL) = (void_reason IS NULL)),
                    CONSTRAINT rent_payments_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rent_payments_agreement_foreign FOREIGN KEY (rental_agreement_id, business_id) REFERENCES rental_agreements(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rent_payments_driver_id_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rent_payments_recorded_by_foreign FOREIGN KEY (recorded_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (recorded_by),
                    CONSTRAINT rent_payments_voided_by_foreign FOREIGN KEY (voided_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (voided_by)
                )
            ");
            $db->statement('CREATE INDEX rent_payments_business_id_index ON rent_payments (business_id)');
            $db->statement('CREATE INDEX rent_payments_agreement_index ON rent_payments (rental_agreement_id)');
            $db->statement('CREATE INDEX rent_payments_driver_id_index ON rent_payments (driver_id)');
            $db->statement('CREATE INDEX rent_payments_recorded_by_index ON rent_payments (recorded_by)');
            $db->statement('CREATE INDEX rent_payments_voided_by_index ON rent_payments (voided_by)');
            $db->statement('CREATE UNIQUE INDEX rent_payments_reference_unique ON rent_payments (business_id, lower(reference)) WHERE reference IS NOT NULL AND voided_at IS NULL');

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            foreach (self::TABLES as $table) {
                $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
                // Rent management is admin-based (rent.* and payments.* permissions are admin-only).
                $db->statement("CREATE POLICY {$table}_admin ON {$table} FOR ALL
                    USING (current_setting('app.role', true) = 'admin')
                    WITH CHECK (current_setting('app.role', true) = 'admin')");
                $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$role}");
                $db->statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $counts = [];
            foreach (self::TABLES as $table) {
                $n = $db->table($table)->count();
                if ($n > 0) {
                    $counts[] = "{$table}: {$n}";
                }
            }
            if ($counts !== []) {
                throw new RuntimeException('Rent tables migration (down) stopped before any change. Rows exist ('.implode(', ', $counts).').');
            }

            foreach (array_reverse(self::TABLES) as $table) {
                $db->statement("DROP TABLE {$table}");
            }
        });
    }

    private function assertUpPreflight(Connection $db): void
    {
        $problems = [];

        foreach (self::TABLES as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                $problems[] = "{$table} already exists.";
            }
        }

        foreach (['vehicle_assignments', 'vehicles', 'drivers'] as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r === null) {
                $problems[] = "{$table} is missing.";
            }
        }

        if (! $db->selectOne('SELECT 1 AS x FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass', ['users_id_business_id_unique', 'public.users'])) {
            $problems[] = 'Expected unique constraint users_id_business_id_unique on users; none found.';
        }

        if ($problems !== []) {
            throw new RuntimeException('Rent tables migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }
};
