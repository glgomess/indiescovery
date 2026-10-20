<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Installs the pgvector extension, which the recommendation schema's embedding columns require. */
return new class extends Migration
{
    /**
     * Creates the vector extension on PostgreSQL and does nothing elsewhere.
     *
     * The guard exists because the suite migrates in-memory SQLite, which has no extensions; without it
     * `php artisan test` cannot migrate. compose.yaml must run an image that ships pgvector
     * (pgvector/pgvector:pg17) or this fails with "could not open extension control file".
     */
    public function up(): void
    {
        if ($this->onPostgres()) {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        }
    }

    /** Removes the extension; any migration that added a vector column must have dropped it first. */
    public function down(): void
    {
        if ($this->onPostgres()) {
            DB::statement('DROP EXTENSION IF EXISTS vector');
        }
    }

    /** True when the default connection is PostgreSQL, the only driver with extensions. */
    private function onPostgres(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }
};
