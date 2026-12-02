<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingLookupTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every read of a moment on a model asks for the time zone. An unset key was never
     * cached (the cache keeps no null), so a status page with a thousand incidents went
     * to the database hundreds of thousands of times and timed out.
     */
    public function test_an_unset_setting_is_looked_up_once_and_a_put_is_seen_at_once(): void
    {
        DB::enableQueryLog();
        foreach (range(1, 50) as $ignored) {
            $this->assertSame('UTC', Setting::get('app.timezone', 'UTC'));
        }
        $lookups = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], '"settings"'));
        $this->assertLessThanOrEqual(1, $lookups->count(), $lookups->count().' lookups of one unset setting');

        Setting::put('app.timezone', 'Europe/Madrid');
        $this->assertSame('Europe/Madrid', Setting::get('app.timezone', 'UTC'));

        Setting::put('page.show_feed', '0');
        $this->assertSame('0', Setting::get('page.show_feed', '1'));
        $this->assertSame('fallback', Setting::get('page.never_set', 'fallback'));
    }
}
