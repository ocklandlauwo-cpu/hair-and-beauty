<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V1 fleet tables: vehicle_types, vehicles, vehicle_status_changes, drivers, guarantors,
 * vehicle_assignments and fleet_documents. All are tenant tables.
 *
 * Composite FKs carry business_id. Deleting a user never deletes fleet history (SET NULL on the
 * column only). Vehicles, types and drivers with history cannot be deleted (RESTRICT); a driver's
 * guarantors go with the driver. fleet_documents.owner_id is polymorphic and has no FK; the
 * application removes documents with their owner.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const TABLES = [
        'vehicle_types', 'vehicles', 'vehicle_status_changes', 'drivers',
        'guarantors', 'vehicle_assignments', 'fleet_documents',
    ];

    private const VEHICLE_STATUSES = ['available', 'assigned', 'maintenance', 'accident', 'stolen', 'disposed'];

    private const DRIVER_STATUSES = ['active', 'inactive', 'blacklisted'];

    private const OWNER_TYPES = ['vehicle', 'driver', 'guarantor'];

    private const DOCUMENT_KINDS = ['photo', 'registration_card', 'insurance', 'licence', 'national_id', 'other'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            // Fail the deploy cleanly if a long query holds a table, rather than queueing requests behind the lock.
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;
            $vStatuses = $this->quotedList(self::VEHICLE_STATUSES);
            $dStatuses = $this->quotedList(self::DRIVER_STATUSES);
            $owners = $this->quotedList(self::OWNER_TYPES);
            $kinds = $this->quotedList(self::DOCUMENT_KINDS);

            $db->statement("
                CREATE TABLE vehicle_types (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    name varchar(60) NOT NULL,
                    is_active boolean NOT NULL DEFAULT true,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT vehicle_types_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT vehicle_types_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id)
                )
            ");
            $db->statement('CREATE INDEX vehicle_types_business_id_index ON vehicle_types (business_id)');
            $db->statement('CREATE UNIQUE INDEX vehicle_types_business_name_unique ON vehicle_types (business_id, lower(name))');

            $db->statement("
                CREATE TABLE vehicles (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_type_id bigint NOT NULL,
                    plate_number varchar(20) NOT NULL,
                    make varchar(60) NULL,
                    model varchar(60) NULL,
                    year smallint NULL,
                    colour varchar(30) NULL,
                    chassis_number varchar(60) NULL,
                    engine_number varchar(60) NULL,
                    purchase_date date NULL,
                    purchase_cost numeric(18,2) NULL,
                    status varchar(20) NOT NULL DEFAULT 'available',
                    notes text NULL,
                    created_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT vehicles_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT vehicles_status_check CHECK (status::text = ANY (ARRAY[{$vStatuses}])),
                    CONSTRAINT vehicles_purchase_cost_check CHECK (purchase_cost IS NULL OR purchase_cost >= 0),
                    CONSTRAINT vehicles_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT vehicles_vehicle_type_id_foreign FOREIGN KEY (vehicle_type_id, business_id) REFERENCES vehicle_types(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT vehicles_created_by_foreign FOREIGN KEY (created_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (created_by)
                )
            ");
            $db->statement('CREATE INDEX vehicles_business_id_index ON vehicles (business_id)');
            $db->statement('CREATE INDEX vehicles_vehicle_type_id_index ON vehicles (vehicle_type_id)');
            $db->statement('CREATE INDEX vehicles_created_by_index ON vehicles (created_by)');
            $db->statement('CREATE INDEX vehicles_business_status_index ON vehicles (business_id, status)');
            $db->statement("CREATE UNIQUE INDEX vehicles_business_plate_unique ON vehicles (business_id, plate_number) WHERE status <> 'disposed'");
            $db->statement("CREATE UNIQUE INDEX vehicles_business_chassis_unique ON vehicles (business_id, chassis_number) WHERE chassis_number IS NOT NULL AND status <> 'disposed'");
            $db->statement("CREATE UNIQUE INDEX vehicles_business_engine_unique ON vehicles (business_id, engine_number) WHERE engine_number IS NOT NULL AND status <> 'disposed'");

            $db->statement("
                CREATE TABLE vehicle_status_changes (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_id bigint NOT NULL,
                    from_status varchar(20) NULL,
                    to_status varchar(20) NOT NULL,
                    reason text NULL,
                    changed_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    CONSTRAINT vehicle_status_changes_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT vehicle_status_changes_from_status_check CHECK (from_status IS NULL OR from_status::text = ANY (ARRAY[{$vStatuses}])),
                    CONSTRAINT vehicle_status_changes_to_status_check CHECK (to_status::text = ANY (ARRAY[{$vStatuses}])),
                    CONSTRAINT vehicle_status_changes_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT vehicle_status_changes_vehicle_id_foreign FOREIGN KEY (vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT vehicle_status_changes_changed_by_foreign FOREIGN KEY (changed_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (changed_by)
                )
            ");
            $db->statement('CREATE INDEX vehicle_status_changes_business_id_index ON vehicle_status_changes (business_id)');
            $db->statement('CREATE INDEX vehicle_status_changes_vehicle_id_index ON vehicle_status_changes (vehicle_id)');
            $db->statement('CREATE INDEX vehicle_status_changes_changed_by_index ON vehicle_status_changes (changed_by)');

            $db->statement("
                CREATE TABLE drivers (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    full_name varchar(150) NOT NULL,
                    phone varchar(20) NOT NULL,
                    national_id varchar(30) NULL,
                    licence_number varchar(40) NULL,
                    licence_class varchar(20) NULL,
                    licence_expiry date NULL,
                    date_of_birth date NULL,
                    address varchar(255) NULL,
                    emergency_contact_name varchar(150) NULL,
                    emergency_contact_phone varchar(20) NULL,
                    status varchar(20) NOT NULL DEFAULT 'active',
                    notes text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT drivers_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT drivers_status_check CHECK (status::text = ANY (ARRAY[{$dStatuses}])),
                    CONSTRAINT drivers_business_phone_unique UNIQUE (business_id, phone),
                    CONSTRAINT drivers_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id)
                )
            ");
            $db->statement('CREATE INDEX drivers_business_id_index ON drivers (business_id)');
            $db->statement('CREATE UNIQUE INDEX drivers_business_national_id_unique ON drivers (business_id, national_id) WHERE national_id IS NOT NULL');

            $db->statement("
                CREATE TABLE guarantors (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    driver_id bigint NOT NULL,
                    full_name varchar(150) NOT NULL,
                    phone varchar(20) NOT NULL,
                    national_id varchar(30) NULL,
                    relationship varchar(60) NULL,
                    address varchar(255) NULL,
                    occupation varchar(100) NULL,
                    notes text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT guarantors_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT guarantors_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT guarantors_driver_id_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE CASCADE
                )
            ");
            $db->statement('CREATE INDEX guarantors_business_id_index ON guarantors (business_id)');
            $db->statement('CREATE INDEX guarantors_driver_id_index ON guarantors (driver_id)');

            $db->statement("
                CREATE TABLE vehicle_assignments (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_id bigint NOT NULL,
                    driver_id bigint NOT NULL,
                    starts_on date NOT NULL,
                    ends_on date NULL,
                    end_reason varchar(255) NULL,
                    assigned_by bigint NULL,
                    ended_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT vehicle_assignments_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT vehicle_assignments_dates_check CHECK (ends_on IS NULL OR ends_on >= starts_on),
                    CONSTRAINT vehicle_assignments_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT vehicle_assignments_vehicle_id_foreign FOREIGN KEY (vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT vehicle_assignments_driver_id_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT vehicle_assignments_assigned_by_foreign FOREIGN KEY (assigned_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (assigned_by),
                    CONSTRAINT vehicle_assignments_ended_by_foreign FOREIGN KEY (ended_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (ended_by)
                )
            ");
            $db->statement('CREATE INDEX vehicle_assignments_business_id_index ON vehicle_assignments (business_id)');
            $db->statement('CREATE INDEX vehicle_assignments_vehicle_id_index ON vehicle_assignments (vehicle_id)');
            $db->statement('CREATE INDEX vehicle_assignments_driver_id_index ON vehicle_assignments (driver_id)');
            $db->statement('CREATE INDEX vehicle_assignments_assigned_by_index ON vehicle_assignments (assigned_by)');
            $db->statement('CREATE INDEX vehicle_assignments_ended_by_index ON vehicle_assignments (ended_by)');
            $db->statement('CREATE UNIQUE INDEX vehicle_assignments_open_vehicle_unique ON vehicle_assignments (business_id, vehicle_id) WHERE ends_on IS NULL');
            $db->statement('CREATE UNIQUE INDEX vehicle_assignments_open_driver_unique ON vehicle_assignments (business_id, driver_id) WHERE ends_on IS NULL');

            $db->statement("
                CREATE TABLE fleet_documents (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    owner_type varchar(20) NOT NULL,
                    owner_id bigint NOT NULL,
                    kind varchar(30) NOT NULL,
                    original_name varchar(255) NOT NULL,
                    mime varchar(100) NOT NULL,
                    size_bytes integer NOT NULL,
                    path varchar(255) NOT NULL,
                    uploaded_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT fleet_documents_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT fleet_documents_path_unique UNIQUE (path),
                    CONSTRAINT fleet_documents_owner_type_check CHECK (owner_type::text = ANY (ARRAY[{$owners}])),
                    CONSTRAINT fleet_documents_kind_check CHECK (kind::text = ANY (ARRAY[{$kinds}])),
                    CONSTRAINT fleet_documents_size_bytes_check CHECK (size_bytes > 0),
                    CONSTRAINT fleet_documents_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT fleet_documents_uploaded_by_foreign FOREIGN KEY (uploaded_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (uploaded_by)
                )
            ");
            $db->statement('CREATE INDEX fleet_documents_business_id_index ON fleet_documents (business_id)');
            $db->statement('CREATE INDEX fleet_documents_uploaded_by_index ON fleet_documents (uploaded_by)');
            $db->statement('CREATE INDEX fleet_documents_owner_index ON fleet_documents (business_id, owner_type, owner_id)');

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            foreach (self::TABLES as $table) {
                $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
                // Fleet management is admin-based (fleet.* permissions are admin-only).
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
                throw new RuntimeException('Fleet tables migration (down) stopped before any change. Rows exist ('.implode(', ', $counts).').');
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

        if (! $db->selectOne('SELECT 1 AS x FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass', ['users_id_business_id_unique', 'public.users'])) {
            $problems[] = 'Expected unique constraint users_id_business_id_unique on users; none found.';
        }

        if ($problems !== []) {
            throw new RuntimeException('Fleet tables migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }

    private function quotedList(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }
};
