<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * businesses get owner_name, address, tin, plan_id (the current plan) and trial_ends_at.
 * owner_name is added nullable here; 090400 backfills Hair & Beauty and makes it NOT NULL.
 * The table-level grants from 2026_11_26_090000 cover the new columns.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE businesses ADD COLUMN owner_name varchar(150) NULL');
            $db->statement('ALTER TABLE businesses ADD COLUMN address varchar(255) NULL');
            $db->statement('ALTER TABLE businesses ADD COLUMN tin varchar(30) NULL');
            $db->statement('ALTER TABLE businesses ADD COLUMN plan_id bigint NULL CONSTRAINT businesses_plan_id_foreign REFERENCES plans(id) ON DELETE RESTRICT');
            $db->statement('ALTER TABLE businesses ADD COLUMN trial_ends_at date NULL');
            $db->statement('CREATE INDEX businesses_plan_id_index ON businesses (plan_id)');
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            foreach (['trial_ends_at', 'plan_id', 'tin', 'address', 'owner_name'] as $column) {
                $db->statement("ALTER TABLE businesses DROP COLUMN IF EXISTS {$column}");
            }
        });
    }
};
