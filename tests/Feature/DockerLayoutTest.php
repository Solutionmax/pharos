<?php

namespace Tests\Feature;

use App\Console\Commands\RunChecks;
use Tests\TestCase;

/**
 * The Docker files that QA of 1.5.0-beta.1 found wrong. The real proof is a
 * container upgrade; these keep the pieces of that fix from drifting apart.
 */
class DockerLayoutTest extends TestCase
{
    public function test_the_database_volume_holds_data_only(): void
    {
        $compose = (string) file_get_contents(base_path('compose.yaml'));

        $this->assertSame(2, substr_count($compose, '- pharos-db:/var/www/html/database/data'));
        $this->assertSame(2, substr_count($compose, 'DB_DATABASE: /var/www/html/database/data/database.sqlite'));
        $this->assertDoesNotMatchRegularExpression('#:/var/www/html/database\s*$#m', $compose, 'no volume may cover the migrations');
    }

    public function test_an_old_layout_gets_the_migrations_of_the_image_before_it_migrates(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

        $this->assertStringContainsString('cp -R database/migrations database/seeders database/factories /opt/pharos/database/', $dockerfile);
        $this->assertStringContainsString('src="/opt/pharos/database/$dir"', $entrypoint);
        $this->assertStringContainsString("-name '*.sqlite*'", $entrypoint, 'a folder with a database file in it is never replaced');
        $this->assertLessThan(strpos($entrypoint, 'php artisan migrate'), strpos($entrypoint, "\nrefresh_database_code\n"));
    }

    public function test_nothing_after_the_entrypoint_runs_artisan_as_root(): void
    {
        $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

        preg_match_all('/^\s*[^#\s].*php artisan .*$/m', $entrypoint, $lines);
        $this->assertCount(6, $lines[0]);
        foreach ($lines[0] as $line) {
            $this->assertStringStartsWith('as_web php artisan ', ltrim($line));
        }
        $this->assertStringContainsString('exec env HOME=/var/www setpriv --reuid="$WEB_USER" --regid="$WEB_USER" --init-groups -- "$@"', $entrypoint);
        $this->assertStringContainsString('if [ "$1" = "apache2-foreground" ]', $entrypoint);
    }

    public function test_the_scheduler_has_a_healthcheck_of_its_own(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $healthcheck = (string) file_get_contents(base_path('docker/healthcheck.sh'));

        $this->assertStringContainsString('CMD ["pharos-healthcheck"]', $dockerfile);
        $this->assertStringContainsString("grep -q 'schedule:work'", $healthcheck);
        $this->assertStringContainsString('/var/www/html/storage/'.RunChecks::SCHEDULER_MARKER, $healthcheck);
    }

    public function test_the_image_brings_a_mysqldump_for_remote_backups(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        $this->assertStringContainsString('FROM mysql:8.4 AS mysql-client', $dockerfile);
        $this->assertStringContainsString('COPY --from=mysql-client /usr/bin/mysqldump /usr/local/bin/mysqldump', $dockerfile);
    }
}
