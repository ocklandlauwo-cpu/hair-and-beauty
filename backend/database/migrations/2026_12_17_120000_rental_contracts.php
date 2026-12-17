<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Contract versions: rental_contracts holds each issued version of an agreement's contract with a
 * frozen snapshot of what its PDF shows, and its approval. Fleet documents may belong to a version
 * (owner type `contract`, the signed copy). Additive; admin only like the other rent tables.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const OWNERS_BEFORE = ['vehicle', 'driver', 'guarantor', 'agreement'];

    private const KINDS = ['photo', 'registration_card', 'insurance', 'licence', 'national_id', 'other', 'signed_contract'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private static function list(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }

    private function owners(Connection $db, array $owners): void
    {
        $db->statement('ALTER TABLE fleet_documents DROP CONSTRAINT fleet_documents_owner_type_check');
        $db->statement('ALTER TABLE fleet_documents ADD CONSTRAINT fleet_documents_owner_type_check CHECK (owner_type::text = ANY (ARRAY['.self::list($owners).']))');
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne('SELECT to_regclass(?) AS r', ['public.rental_contracts'])->r !== null) {
                throw new RuntimeException('Contract versions migration (up) stopped before any change. rental_contracts already exists.');
            }
            $expr = self::CURRENT_BUSINESS;
            $user = fn (string $col) => "CONSTRAINT rental_contracts_{$col}_foreign FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL ({$col})";
            $db->statement("
                CREATE TABLE rental_contracts (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    rental_agreement_id bigint NOT NULL,
                    version integer NOT NULL,
                    snapshot jsonb NOT NULL,
                    status varchar(12) NOT NULL DEFAULT 'issued',
                    issued_by bigint NULL,
                    issued_at timestamp(0) without time zone NOT NULL,
                    approved_by bigint NULL,
                    approved_at timestamp(0) without time zone NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT rental_contracts_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rental_contracts_agreement_version_unique UNIQUE (rental_agreement_id, version),
                    CONSTRAINT rental_contracts_version_check CHECK (version >= 1),
                    CONSTRAINT rental_contracts_status_check CHECK (status::text = ANY (ARRAY['issued'::text, 'approved'::text, 'superseded'::text])),
                    -- Approved has an approval time; issued has none; superseded keeps whatever it had.
                    CONSTRAINT rental_contracts_approval_check CHECK ((status <> 'approved' OR approved_at IS NOT NULL) AND (status <> 'issued' OR approved_at IS NULL)),
                    CONSTRAINT rental_contracts_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rental_contracts_agreement_foreign FOREIGN KEY (rental_agreement_id, business_id) REFERENCES rental_agreements(id, business_id) ON DELETE RESTRICT,
                    {$user('issued_by')},
                    {$user('approved_by')}
                )
            ");
            foreach (['rental_agreement_id', 'issued_by', 'approved_by'] as $col) {
                $db->statement("CREATE INDEX rental_contracts_{$col}_index ON rental_contracts ({$col})");
            }
            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement('ALTER TABLE rental_contracts ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE rental_contracts FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON rental_contracts AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            $db->statement("CREATE POLICY rental_contracts_admin ON rental_contracts FOR ALL
                USING (current_setting('app.role', true) = 'admin')
                WITH CHECK (current_setting('app.role', true) = 'admin')");
            // Versions are never deleted.
            $db->statement("GRANT SELECT, INSERT, UPDATE ON rental_contracts TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE rental_contracts_id_seq TO {$role}");

            $this->owners($db, [...self::OWNERS_BEFORE, 'contract']);
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE rental_contracts NO FORCE ROW LEVEL SECURITY');
            $n = $db->table('rental_contracts')->count() + $db->table('fleet_documents')->where('owner_type', 'contract')->count();
            if ($n > 0) {
                throw new RuntimeException("Contract versions migration (down) stopped before any change. {$n} contract versions or their documents exist.");
            }
            $this->owners($db, self::OWNERS_BEFORE);
            $db->statement('DROP TABLE rental_contracts');
        });
    }
};
