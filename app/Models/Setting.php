<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Services\PageContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    use Auditable;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * A setting's value is only as sensitive as its key. The signing secret and
     * the licence key sit in this table next to the brand colour, so the value
     * is redacted per row instead of per column. That a rotation happened, and
     * by whom, is still recorded; only the value itself is withheld.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function auditFilter(array $changes): array
    {
        $sensitive = str((string) $this->getAttribute('key'))
            ->contains(['secret', 'token', 'password', 'passphrase', 'license.key']);

        if ($sensitive && isset($changes['value'])) {
            $changes['value'] = ['from' => '****', 'to' => '****'];
        }

        return $changes;
    }

    /**
     * Stands in the cache for a key that has no row. The cache never keeps a null, so an
     * unset key (the time zone on most installs) went to the database on every read.
     */
    private const UNSET = "\0pharos:unset";

    /**
     * Cache::memo(): a page reads the same settings thousands of times (every time a
     * moment on a model is read in the installation's zone), so the cache store is
     * asked once per request and the rest comes from memory. put() clears both.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::isPageKey($key)) {
            $pageId = app(PageContext::class)->id();
            $value = Cache::memo()->rememberForever(
                "status_page.$pageId.setting.$key",
                fn () => StatusPageSetting::query()
                    ->where('status_page_id', $pageId)
                    ->where('key', $key)
                    ->value('value') ?? self::UNSET,
            );
        } else {
            $value = Cache::memo()->rememberForever("setting.$key", fn () => self::find($key)?->value ?? self::UNSET);
        }

        return $value === self::UNSET || $value === null ? $default : $value;
    }

    public static function put(string $key, mixed $value): void
    {
        if (self::isPageKey($key)) {
            $pageId = app(PageContext::class)->id();
            StatusPageSetting::updateOrCreate(
                ['status_page_id' => $pageId, 'key' => $key],
                ['value' => $value],
            );
            Cache::memo()->forget("status_page.$pageId.setting.$key");

            return;
        }

        self::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::memo()->forget("setting.$key");
    }

    public static function isPageKey(string $key): bool
    {
        return str_starts_with($key, 'brand.')
            || str_starts_with($key, 'page.')
            || str_starts_with($key, 'subscribers.')
            || str_starts_with($key, 'mail.template.')
            || $key === 'integrations.webhook_secret';
    }
}
