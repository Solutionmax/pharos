<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * MariaDB before 10.10 gives the first timestamp of a table that has no default
 * "ON UPDATE CURRENT_TIMESTAMP", so it moves with every change to the row, and
 * refuses the table at the second one. Many hosts still run such a version.
 */
class MigrationTimestampsTest extends TestCase
{
    public function test_every_timestamp_is_nullable_or_has_a_default_of_its_own(): void
    {
        $bare = [];
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [] as $file) {
            preg_match_all('/->timestamp\([^;]*;/', (string) file_get_contents($file), $found);
            foreach ($found[0] as $column) {
                if (! preg_match('/->(nullable|useCurrent)\(\)/', $column)) {
                    $bare[] = basename($file).': '.$column;
                }
            }
        }

        $this->assertSame([], $bare);
    }
}
