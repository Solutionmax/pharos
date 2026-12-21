<?php

namespace App\Console\Commands;

use App\Services\ReleaseSecurity;
use App\Services\Updater;
use Illuminate\Console\Command;

/**
 * Signs a release manifest. Vendor side only; the private key never ships.
 *
 * --security=file.json adds the optional "security" block that turns the update
 * notice in the admin amber (recommended) or red (required) for every install
 * below fixed_in. The file holds the block itself:
 *
 *   {"fixed_in": "1.4.3", "level": "required", "summary": "One line for the banner.",
 *    "advisories": [{"id": "CVE-2026-12345", "package": "vendor/package",
 *                    "title": "What it is", "impact": "What it means for an installation",
 *                    "severity": "high"}]}
 *
 * A later ordinary release passes the same file again, for as long as installs
 * below fixed_in should keep the notice. The rules are the ones an installation
 * applies (App\Services\ReleaseSecurity), so a block it would ignore is refused here.
 */
class SignRelease extends Command
{
    protected $signature = 'pharos:release:sign
        {version : The version being released, e.g. 1.1.0}
        {url : Where the release archive can be downloaded}
        {archive : Local path to that archive, to hash it}
        {--notes= : One line for the operator}
        {--key= : Ed25519 secret key (hex), defaults to PHAROS_LICENSE_SECRET_FILE}
        {--released-at= : UTC moment to sign (Y-m-d\\TH:i:s\\Z), e.g. the one of latest.json for a test manifest}
        {--security= : JSON file with the security block (fixed_in, level, summary, advisories)}
        {--support-until= : Last month of security support, YYYY-MM (shown in the admin, CRA art. 13(19))}';

    protected $description = 'Sign a release manifest (vendor side)';

    /** Needs the vendor's secret key: not listed for the people running Pharos. */
    protected $hidden = true;

    public function handle(): int
    {
        $releasedAt = $this->option('released-at') ?: now('UTC')->format('Y-m-d\\TH:i:s\\Z');
        if (! preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/', $releasedAt)) {
            $this->error('--released-at must look like 2026-11-15T12:00:00Z.');

            return self::FAILURE;
        }

        $path = $this->option('key') ?: config('pharos.license_secret_file');

        if (! $path || ! is_readable($path)) {
            $this->error('No readable secret key. Pass --key=/path/to/key or set PHAROS_LICENSE_SECRET_FILE.');

            return self::FAILURE;
        }

        $archive = $this->argument('archive');

        if (! is_readable($archive)) {
            $this->error("Cannot read {$archive}.");

            return self::FAILURE;
        }

        $version = ltrim($this->argument('version'), 'v');
        $security = null;

        if ($this->option('security')) {
            $security = $this->securityBlock((string) $this->option('security'), $version);

            if ($security === null) {
                return self::FAILURE;
            }
        }

        $supportUntil = $this->option('support-until');

        if ($supportUntil !== null && Updater::supportUntil($supportUntil) === null) {
            $this->error('--support-until must look like 2032-12 (year and month).');

            return self::FAILURE;
        }

        $payload = json_encode([
            'purpose' => 'pharos-release',
            'version' => $version,
            'url' => $this->argument('url'),
            'sha256' => hash_file('sha256', $archive),
            'notes' => $this->option('notes') ?: '',
            // To the second, in UTC: installs refuse a manifest older than the
            // newest they accepted, so two releases on one day must still differ.
            // A test manifest takes the moment of latest.json, so an install that took the test
            // does not later refuse the real manifest of the same release as older.
            'released_at' => $releasedAt,
            // Only when asked for: a manifest without it is an ordinary release.
            ...($security !== null ? ['security' => $security] : []),
            // The end of security support, shown on Updates and, once passed, above every admin screen.
            ...($supportUntil !== null ? ['support_until' => $supportUntil] : []),
        ], JSON_UNESCAPED_SLASHES);

        $signature = sodium_crypto_sign_detached($payload, sodium_hex2bin(trim(file_get_contents($path))));

        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        $this->line($b64($payload).'.'.$b64($signature));

        return self::SUCCESS;
    }

    /**
     * The security block from a JSON file, in the shape installations accept,
     * or null after saying what is wrong with it.
     *
     * @return array<string, mixed>|null
     */
    protected function securityBlock(string $path, string $version): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return null;
        }

        $block = json_decode((string) file_get_contents($path), true);

        if (! is_array($block)) {
            $this->error("{$path} is not a JSON object.");

            return null;
        }

        $problems = ReleaseSecurity::problems($block, $version);

        if ($problems !== []) {
            $this->error("The security block in {$path} would be ignored by installations:");
            foreach ($problems as $problem) {
                $this->line('  - '.$problem);
            }

            return null;
        }

        return ReleaseSecurity::parse($block, $version);
    }
}
