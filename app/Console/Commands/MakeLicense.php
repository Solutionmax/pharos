<?php

namespace App\Console\Commands;

use App\Services\License;
use Illuminate\Console\Command;

/**
 * Signs a licence key. Runs on our side only, never at a customer.
 * The private key lives outside the repository.
 */
class MakeLicense extends Command
{
    protected $signature = 'pharos:license:sign
        {email : Who the licence is for}
        {--features=brand_pack : Comma separated}
        {--key= : Path to the Ed25519 secret key (hex), defaults to PHAROS_LICENSE_SECRET_FILE}
        {--months= : Term in months; leave off for a key that never expires}
        {--domain= : Status page domain the key is tied to; leave off for a key that works anywhere}
        {--status-pages= : Positive maximum number of active status pages; leave off for unlimited}
        {--extra-pages= : Pages from Pages packs (3 per pack), kept after the term ends}';

    protected $description = 'Sign a licence key (vendor side)';

    /** Needs the vendor's secret key: not listed for the people running Pharos. */
    protected $hidden = true;

    public function handle(): int
    {
        $path = $this->option('key') ?: config('pharos.license_secret_file');

        if (! $path || ! is_readable($path)) {
            $this->error('No readable secret key. Pass --key=/path/to/key or set PHAROS_LICENSE_SECRET_FILE.');

            return self::FAILURE;
        }

        $secret = sodium_hex2bin(trim(file_get_contents($path)));

        $features = array_values(array_filter(array_map('trim', explode(',', $this->option('features')))));
        $statusPages = $this->option('status-pages');

        if ($statusPages !== null) {
            $statusPages = filter_var($statusPages, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($statusPages === false || ! in_array(License::FEATURE_MULTI_PAGES, $features, true)) {
                $this->error('A positive --status-pages limit requires the multi_pages feature.');

                return self::FAILURE;
            }
        }

        $extraPages = $this->option('extra-pages');

        if ($extraPages !== null) {
            $extraPages = filter_var($extraPages, FILTER_VALIDATE_INT, ['options' => ['min_range' => License::PAGES_PER_PACK, 'max_range' => License::MAX_EXTRA_PAGES]]);

            if ($extraPages === false || $extraPages % License::PAGES_PER_PACK !== 0) {
                $this->error('--extra-pages must be a multiple of '.License::PAGES_PER_PACK.', at most '.License::MAX_EXTRA_PAGES.'.');

                return self::FAILURE;
            }
        }

        $claims = [
            'product' => 'pharos',
            'issued_to' => $this->argument('email'),
            'features' => $features,
            'issued_at' => now()->toDateString(),
        ];

        $limits = array_filter(['status_pages' => $statusPages, 'extra_pages' => $extraPages], fn ($v) => $v !== null);

        if ($limits !== []) {
            $claims['limits'] = $limits;
        }

        // A yearly subscription needs a key that stops; a perpetual one must not
        // carry the claim at all, so leaving the option off means forever.
        if ($domain = trim((string) $this->option('domain'))) {
            $claims['issued_for'] = License::normaliseHost($domain);
        }

        if ($months = (int) $this->option('months')) {
            $claims['expires_at'] = now()->addMonths($months)->toDateString();
        }

        $payload = json_encode($claims, JSON_UNESCAPED_SLASHES);

        $signature = sodium_crypto_sign_detached($payload, $secret);

        $this->line($this->b64($payload).'.'.$this->b64($signature));

        return self::SUCCESS;
    }

    protected function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
