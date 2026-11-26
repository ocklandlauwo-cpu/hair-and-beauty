<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phones are stored in PhoneNumber::normalize form (digits only). The model mutator does
 * that; this CHECK stops raw inserts/updates from storing formatted numbers, which the
 * unique index would otherwise treat as different phones.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        DB::connection($this->connection)->statement("ALTER TABLE users ADD CONSTRAINT users_phone_digits_check CHECK (phone IS NULL OR phone ~ '^[0-9]+$')");
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_phone_digits_check');
    }
};
