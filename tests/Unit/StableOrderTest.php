<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A new component starts at position 0, so many share one. SQLite then happens to
 * keep the order they were made in; MySQL gives them in any order, and the status
 * page could change from one visit to the next.
 */
class StableOrderTest extends TestCase
{
    public function test_every_sort_on_position_has_the_id_behind_it(): void
    {
        $loose = [];
        $files = new \AppendIterator;
        foreach (['app', 'resources/views'] as $folder) {
            $files->append(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/'.$folder, \FilesystemIterator::SKIP_DOTS)));
        }
        foreach ($files as $file) {
            preg_match_all("/orderBy\('position'\)(?!->orderBy\('(components\.)?id'\)).{0,40}/", (string) file_get_contents((string) $file), $found);
            foreach ($found[0] as $sort) {
                $loose[] = $file->getFilename().': '.$sort;
            }
        }

        $this->assertSame([], $loose);
    }
}
