<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rent-to-own: rental_agreements gains its kind (rent | rent_to_own), the contract amounts and the
 * ownership-transfer record (status `completed`); vehicles (and their status history) gain the status
 * `transferred`. Existing agreements stay `rent`; nothing else changes.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const STATUSES_BEFORE = ['available', 'assigned', 'maintenance', 'accident', 'stolen', 'disposed'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private static function list(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }

    private function vehicleStatuses(Connection $db, array $statuses): void
    {
        $list = self::list($statuses);
        $db->statement('ALTER TABLE vehicles DROP CONSTRAINT vehicles_status_check');
        $db->statement("ALTER TABLE vehicles ADD CONSTRAINT vehicles_status_check CHECK (status::text = ANY (ARRAY[{$list}]))");
        $db->statement('ALTER TABLE vehicle_status_changes DROP CONSTRAINT vehicle_status_changes_from_status_check');
        $db->statement("ALTER TABLE vehicle_status_changes ADD CONSTRAINT vehicle_status_changes_from_status_check CHECK (from_status IS NULL OR from_status::text = ANY (ARRAY[{$list}]))");
        $db->statement('ALTER TABLE vehicle_status_changes DROP CONSTRAINT vehicle_status_changes_to_status_check');
        $db->statement("ALTER TABLE vehicle_status_changes ADD CONSTRAINT vehicle_status_changes_to_status_check CHECK (to_status::text = ANY (ARRAY[{$list}]))");
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'rental_agreements' AND column_name = 'kind'")) {
                throw new RuntimeException('Rent-to-own migration (up) stopped before any change. rental_agreements.kind already exists.');
            }

            $db->statement("
                ALTER TABLE rental_agreements
                    ADD COLUMN kind varchar(12) NOT NULL DEFAULT 'rent',
                    ADD COLUMN contract_total numeric(18,2) NULL,
                    ADD COLUMN purchase_deposit numeric(18,2) NOT NULL DEFAULT 0,
                    ADD COLUMN cash_value numeric(18,2) NULL,
                    ADD COLUMN transferred_on date NULL,
                    ADD COLUMN transfer_reference varchar(200) NULL,
                    ADD COLUMN transfer_notes text NULL,
                    ADD COLUMN transferred_by bigint NULL
            ");
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_status_check');
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_status_check CHECK (status::text = ANY (ARRAY['active'::text, 'ended'::text, 'completed'::text]))");
            $db->statement("
                ALTER TABLE rental_agreements
                    ADD CONSTRAINT rental_agreements_kind_check CHECK (kind::text = ANY (ARRAY['rent'::text, 'rent_to_own'::text])),
                    ADD CONSTRAINT rental_agreements_contract_check CHECK (
                        (kind = 'rent' AND contract_total IS NULL AND purchase_deposit = 0 AND cash_value IS NULL)
                        OR (kind = 'rent_to_own' AND contract_total > 0 AND purchase_deposit >= 0 AND purchase_deposit < contract_total
                            AND (cash_value IS NULL OR cash_value >= 0))),
                    ADD CONSTRAINT rental_agreements_completed_check CHECK (
                        (status = 'completed') = (transferred_on IS NOT NULL)
                        AND (status <> 'completed' OR kind = 'rent_to_own')),
                    ADD CONSTRAINT rental_agreements_transferred_by_foreign FOREIGN KEY (transferred_by, business_id)
                        REFERENCES users(id, business_id) ON DELETE SET NULL (transferred_by)
            ");
            $db->statement('CREATE INDEX rental_agreements_transferred_by_index ON rental_agreements (transferred_by)');

            $this->vehicleStatuses($db, [...self::STATUSES_BEFORE, 'transferred']);
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE rental_agreements NO FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE vehicles NO FORCE ROW LEVEL SECURITY');
            $rto = $db->table('rental_agreements')->where('kind', 'rent_to_own')->count();
            $transferred = $db->table('vehicles')->where('status', 'transferred')->count();
            $db->statement('ALTER TABLE rental_agreements FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE vehicles FORCE ROW LEVEL SECURITY');
            if ($rto + $transferred > 0) {
                throw new RuntimeException("Rent-to-own migration (down) stopped before any change. {$rto} rent-to-own agreement(s), {$transferred} transferred vehicle(s).");
            }

            $this->vehicleStatuses($db, self::STATUSES_BEFORE);
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_completed_check, DROP CONSTRAINT rental_agreements_contract_check, DROP CONSTRAINT rental_agreements_kind_check, DROP CONSTRAINT rental_agreements_transferred_by_foreign');
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_status_check');
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_status_check CHECK (status::text = ANY (ARRAY['active'::text, 'ended'::text]))");
            $db->statement('ALTER TABLE rental_agreements DROP COLUMN kind, DROP COLUMN contract_total, DROP COLUMN purchase_deposit,
                DROP COLUMN cash_value, DROP COLUMN transferred_on, DROP COLUMN transfer_reference, DROP COLUMN transfer_notes, DROP COLUMN transferred_by');
        });
    }
};
