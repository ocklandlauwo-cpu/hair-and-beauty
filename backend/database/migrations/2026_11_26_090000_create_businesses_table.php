<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 80)->unique();
            $table->string('industry', 50);
            $table->string('contact_phone', 20)->nullable();
            $table->string('contact_email')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('businesses')->insert([
            'id' => 1,
            'name' => 'Hair & Beauty Intelligence',
            'slug' => 'hair-beauty',
            'industry' => 'beauty',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::statement("SELECT setval('businesses_id_seq', (SELECT MAX(id) FROM businesses))");

        $role = config('database.connections.pgsql.username');
        DB::statement('GRANT SELECT, INSERT, UPDATE ON businesses TO "'.str_replace('"', '""', $role).'"');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE businesses_id_seq TO "'.str_replace('"', '""', $role).'"');
    }

    public function down(): void
    {
        Schema::dropIfExists('businesses');
    }
};
