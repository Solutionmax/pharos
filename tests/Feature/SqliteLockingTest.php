<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A request that reads and then writes in one transaction asked SQLite for the
 * write lock only at its first write; when another writer (the scheduler) held
 * it, SQLite refused at once with "database is locked" instead of waiting the
 * busy timeout. A transaction takes the write lock when it begins, and waits.
 */
class SqliteLockingTest extends TestCase
{
    public function test_a_transaction_takes_the_write_lock_when_it_begins(): void
    {
        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Laravel sets the SQLite transaction mode from PHP 8.4 on.');
        }

        $file = tempnam(sys_get_temp_dir(), 'pharos-lock-');
        config(['database.connections.locking' => ['database' => $file] + config('database.connections.sqlite')]);
        $other = new \PDO('sqlite:'.$file);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $other->setAttribute(\PDO::ATTR_TIMEOUT, 1);

        try {
            DB::connection('locking')->transaction(function () use ($other) {
                DB::connection('locking')->select('select 1');
                try {
                    $other->exec('BEGIN IMMEDIATE');
                    $other->exec('ROLLBACK');
                    $this->fail('Another writer got the lock while this transaction was open.');
                } catch (\PDOException $e) {
                    $this->assertStringContainsString('locked', $e->getMessage());
                }
            });
        } finally {
            DB::purge('locking');
            $other = null;
            @unlink($file);
        }
    }
}
