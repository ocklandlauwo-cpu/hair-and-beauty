<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * impersonation_logs: one row per Super Admin "Log in as" session (a platform table, no RLS).
 * token_id is the Sanctum personal_access_tokens id; it has no FK because the token is
 * deleted when the session ends, and the log must outlive it.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $db->getSchemaBuilder()->create('impersonation_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('super_admin_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->unsignedBigInteger('token_id')->nullable();
                $table->timestamp('started_at');
                $table->timestamp('ended_at')->nullable();
                $table->string('ip', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamps();

                $table->index('token_id');
                $table->index(['business_id', 'started_at']);
            });

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement("GRANT SELECT, INSERT, UPDATE ON impersonation_logs TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE impersonation_logs_id_seq TO {$role}");
        });
    }

    public function down(): void
    {
        DB::connection($this->connection)->getSchemaBuilder()->dropIfExists('impersonation_logs');
    }
};
