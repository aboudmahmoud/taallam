<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase as LaravelRefreshDatabase;

/**
 * Laravel's RefreshDatabase (a transaction per test), with the schema rebuilt only when a
 * migration changed ({@see SchemaFingerprint}). Tests use this one.
 */
trait RefreshDatabase
{
    use LaravelRefreshDatabase {
        LaravelRefreshDatabase::migrateDatabases as freshMigrateDatabases;
        LaravelRefreshDatabase::migrateDatabasesWithoutEvents as freshMigrateDatabasesWithoutEvents;
    }

    protected function migrateDatabases(): void
    {
        SchemaFingerprint::migrateIfChanged(fn () => $this->freshMigrateDatabases());
    }

    protected function migrateDatabasesWithoutEvents(): void
    {
        SchemaFingerprint::migrateIfChanged(fn () => $this->freshMigrateDatabasesWithoutEvents());
    }
}
