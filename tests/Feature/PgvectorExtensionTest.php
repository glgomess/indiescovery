<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Covers the migration that installs pgvector, which the recommendation schema depends on. */
class PgvectorExtensionTest extends TestCase
{
    /** Returns the pgvector migration instance, loaded by path since migrations are anonymous classes. */
    private function migration(): object
    {
        return require database_path('migrations/2026_10_19_000000_enable_pgvector.php');
    }

    /**
     * On PostgreSQL the migration must issue CREATE EXTENSION, because every later migration that
     * declares a `vector` column fails without it.
     */
    public function test_it_creates_the_extension_on_postgres(): void
    {
        $statements = $this->captureStatements(fn () => $this->migration()->up(), 'pgsql');

        $this->assertNotEmpty($statements, 'the migration must run something on postgres');
        $this->assertStringContainsStringIgnoringCase('create extension', $statements[0]);
        $this->assertStringContainsStringIgnoringCase('vector', $statements[0]);
    }

    /**
     * The suite runs on SQLite, which has no extensions. The migration must skip rather than throw,
     * or `php artisan test` cannot migrate at all.
     */
    public function test_it_is_a_no_op_off_postgres(): void
    {
        $this->assertSame([], $this->captureStatements(fn () => $this->migration()->up(), 'sqlite'));
        $this->assertSame([], $this->captureStatements(fn () => $this->migration()->down(), 'sqlite'));
    }

    /** Runs $run with the default driver reported as $driver, collecting the SQL it would execute. */
    private function captureStatements(callable $run, string $driver): array
    {
        config(['database.default' => 'capture', 'database.connections.capture' => [
            'driver' => $driver,
            'database' => ':memory:',
        ]]);
        DB::purge('capture');

        // pretend() collects the SQL without connecting, so neither driver needs a running server.
        return array_column(DB::connection('capture')->pretend($run), 'query');
    }
}
