<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fleet documents can belong to a rental agreement (the signed contract): owner type `agreement` and
 * kind `signed_contract`. Only the two checks change; existing rows already meet them.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const OWNERS_BEFORE = ['vehicle', 'driver', 'guarantor'];

    private const KINDS_BEFORE = ['photo', 'registration_card', 'insurance', 'licence', 'national_id', 'other'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private static function list(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }

    private function checks(Connection $db, array $owners, array $kinds): void
    {
        $db->statement('ALTER TABLE fleet_documents DROP CONSTRAINT fleet_documents_owner_type_check');
        $db->statement('ALTER TABLE fleet_documents ADD CONSTRAINT fleet_documents_owner_type_check CHECK (owner_type::text = ANY (ARRAY['.self::list($owners).']))');
        $db->statement('ALTER TABLE fleet_documents DROP CONSTRAINT fleet_documents_kind_check');
        $db->statement('ALTER TABLE fleet_documents ADD CONSTRAINT fleet_documents_kind_check CHECK (kind::text = ANY (ARRAY['.self::list($kinds).']))');
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->checks($db, [...self::OWNERS_BEFORE, 'agreement'], [...self::KINDS_BEFORE, 'signed_contract']);
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('fleet_documents')->where('owner_type', 'agreement')->orWhere('kind', 'signed_contract')->count();
            if ($n > 0) {
                throw new RuntimeException("Agreement documents migration (down) stopped before any change. {$n} agreement documents exist.");
            }
            $this->checks($db, self::OWNERS_BEFORE, self::KINDS_BEFORE);
        });
    }
};
