<?php

namespace Tests\Feature;

use Tests\TestCase;

class MovePharosLinksTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pharos-env-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir), ['.', '..']) as $name) {
            $path = $this->dir.'/'.$name;
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_15_090000_move_pharos_links_to_pharosstatus_app.php');
    }

    public function test_the_links_an_installer_wrote_move_to_the_new_domain_and_nothing_else_changes(): void
    {
        $env = $this->dir.'/.env';
        file_put_contents($env, implode("\n", [
            'APP_KEY=base64:abc=',
            'APP_URL=https://pharos.solutionmax.net',
            'PHAROS_DOCS_URL=https://pharos.solutionmax.net/docs',
            'PHAROS_BUY_URL="https://pharos.solutionmax.net/#pricing"',
            'PHAROS_PORTAL_BUY_URL=https://pharos.solutionmax.net/account/buy',
            'PHAROS_UPDATE_URL=https://pharos.solutionmax.net/releases/latest.json',
            '# PHAROS_UPDATE_URL=https://pharos.solutionmax.net/releases/latest.json',
            '',
        ]));
        chmod($env, 0640);

        $this->migration()->rewrite($env);

        $this->assertSame(implode("\n", [
            'APP_KEY=base64:abc=',
            'APP_URL=https://pharos.solutionmax.net',
            'PHAROS_DOCS_URL=https://pharosstatus.app/docs',
            'PHAROS_BUY_URL="https://pharosstatus.app/#pricing"',
            'PHAROS_PORTAL_BUY_URL=https://pharosstatus.app/account/buy',
            'PHAROS_UPDATE_URL=https://pharosstatus.app/releases/latest.json',
            '# PHAROS_UPDATE_URL=https://pharos.solutionmax.net/releases/latest.json',
            '',
        ]), file_get_contents($env));
        clearstatcache();
        $this->assertSame(0640, fileperms($env) & 0777);
        $this->assertSame(['.env'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    public function test_the_web_server_keeps_its_env_when_root_runs_the_update(): void
    {
        if (posix_geteuid() !== 0) {
            $this->markTestSkipped('Only root can hand a file to another user.');
        }
        $env = $this->dir.'/.env';
        file_put_contents($env, "PHAROS_UPDATE_URL=https://pharos.solutionmax.net/releases/latest.json\n");
        chmod($env, 0600);
        chown($env, 33);
        chgrp($env, 33);

        $this->migration()->rewrite($env);

        clearstatcache();
        $this->assertSame("PHAROS_UPDATE_URL=https://pharosstatus.app/releases/latest.json\n", file_get_contents($env));
        $this->assertSame([33, 33, 0600], [fileowner($env), filegroup($env), fileperms($env) & 0777]);
    }

    public function test_a_linked_env_keeps_its_link_and_the_shared_file_moves(): void
    {
        mkdir($this->dir.'/shared');
        $shared = $this->dir.'/shared/.env';
        file_put_contents($shared, "PHAROS_DOCS_URL=https://pharos.solutionmax.net/docs\n");
        symlink($shared, $this->dir.'/.env');

        $this->migration()->rewrite($this->dir.'/.env');

        $this->assertTrue(is_link($this->dir.'/.env'));
        $this->assertSame("PHAROS_DOCS_URL=https://pharosstatus.app/docs\n", file_get_contents($shared));
        $this->assertSame(['.env'], array_values(array_diff(scandir($this->dir.'/shared'), ['.', '..'])));
        unlink($this->dir.'/.env');
        unlink($shared);
    }

    public function test_an_address_someone_chose_stays(): void
    {
        $env = $this->dir.'/.env';
        $own = "PHAROS_UPDATE_URL=http://10.0.0.5:3003/latest.json\nPHAROS_DOCS_URL=https://docs.example.com\n";
        file_put_contents($env, $own);
        touch($env, 1_000_000_000);

        $this->migration()->rewrite($env);

        clearstatcache();
        $this->assertSame($own, file_get_contents($env));
        $this->assertSame(1_000_000_000, filemtime($env));
    }

    public function test_no_env_file_is_no_problem(): void
    {
        $this->migration()->rewrite($this->dir.'/.env');

        $this->assertFileDoesNotExist($this->dir.'/.env');
    }

    public function test_the_migration_never_stops_an_update(): void
    {
        $env = $this->dir.'/.env';
        file_put_contents($env, "PHAROS_UPDATE_URL=https://pharos.solutionmax.net/releases/latest.json\n");
        // The new file cannot be written (root ignores modes, a folder in the way does not).
        mkdir($this->dir.'/.env.new');

        $this->migration()->rewrite($env);

        $this->assertSame("PHAROS_UPDATE_URL=https://pharos.solutionmax.net/releases/latest.json\n", file_get_contents($env));
    }
}
