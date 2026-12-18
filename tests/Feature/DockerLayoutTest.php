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
        $this->assertCount(7, $lines[0]);
        foreach ($lines[0] as $line) {
            $this->assertStringStartsWith('as_web php artisan ', ltrim($line));
        }
        // A scheduler stopped halfway left a task's overlap lock: at its start every lock is stale.
        $this->assertMatchesRegularExpression('/\*" schedule:work "\*\)\s+as_web php artisan schedule:clear-cache/', $entrypoint);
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

    /** Only the updater service holds the Docker socket; app and scheduler only read what it reports. */
    public function test_only_the_updater_service_has_the_docker_socket(): void
    {
        $compose = (string) file_get_contents(base_path('compose.yaml'));
        $services = preg_split('/^  (?=[a-z]+:\s*$)/m', (string) strstr($compose, "\nservices:\n"));
        $byName = [];
        foreach ($services as $block) {
            $byName[strtok($block, ':')] = $block;
        }

        $this->assertSame(1, preg_match_all('/^.*docker\.sock.*$/m', $compose), 'one line in compose.yaml mounts the socket');
        $this->assertStringContainsString('- /var/run/docker.sock:/var/run/docker.sock', $byName['updater']);
        $this->assertMatchesRegularExpression('/image: docker:\d+\.\d+\.\d+-cli\n/', $byName['updater'], 'the docker CLI is pinned');
        $this->assertStringContainsString('network_mode: none', $byName['updater']);
        $this->assertStringContainsString('- .:/project', $byName['updater']);
        $this->assertStringContainsString('- pharos-storage:/storage', $byName['updater']);
        $this->assertStringContainsString('PHAROS_UPDATER_FROM: ghcr.io/solutionmax/pharos:${PHAROS_VERSION:-latest}', $byName['updater']);
        $this->assertStringContainsString('- pharos-updater:/var/lib/pharos-updater:ro', $byName['app']);
        $this->assertStringNotContainsString('pharos-updater', $byName['scheduler']);
        foreach (['app', 'scheduler'] as $name) {
            $this->assertStringContainsString('image: ghcr.io/solutionmax/pharos:${PHAROS_VERSION:-latest}', $byName[$name], 'the updater sets the tag through PHAROS_VERSION');
        }
    }

    public function test_the_image_carries_the_updater_script(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $script = (string) file_get_contents(base_path('docker/updater.sh'));

        $this->assertStringContainsString('COPY docker/updater.sh /usr/local/bin/pharos-updater', $dockerfile);
        $this->assertMatchesRegularExpression('/^UPDATER_VERSION=\d+$/m', $script, 'a newer image hands over to its own script by this number');
        $this->assertStringContainsString('IMAGE="${PHAROS_UPDATER_IMAGE:-ghcr.io/solutionmax/pharos}"', $script);
        $this->assertStringContainsString('REQUEST="$STORAGE/app/ota/update-request.json"', $script);
        $this->assertSame(storage_path('app/ota/update-request.json'), config('pharos.update.request_file'));
    }

    /** docker/updater.sh against a fake docker: tests/docker/updater-test.sh. */
    public function test_the_updater_script_passes_its_shell_test(): void
    {
        exec('sh '.escapeshellarg(base_path('tests/docker/updater-test.sh')).' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertMatchesRegularExpression('/^\d+ passed, 0 failed$/m', implode("\n", $output));
    }

    public function test_the_image_brings_a_mysqldump_for_remote_backups(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        $this->assertStringContainsString('FROM mysql:8.4 AS mysql-client', $dockerfile);
        $this->assertStringContainsString('COPY --from=mysql-client /usr/bin/mysqldump /usr/local/bin/mysqldump', $dockerfile);
    }
}
