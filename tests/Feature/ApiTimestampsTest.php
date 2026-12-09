<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ApiToken;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A time the API answers is the moment that was stored, in the installation's zone. */
class ApiTimestampsTest extends TestCase
{
    use RefreshDatabase;

    private string $plain;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('app.timezone', 'Europe/Amsterdam');
        [, $this->plain] = ApiToken::issue('write', User::factory()->create(['role' => UserRole::Admin]), null, 'write');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Twice in one second, updated_at is not dirty and the query builder adds a fresh
     * one as text: read as local time, it was stored an hour early.
     */
    public function test_updates_within_one_second_answer_and_store_the_same_moment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 16:36:14', 'UTC'));
        $component = Component::create(['name' => 'API']);

        foreach ([1, 2, 2, 3, 1] as $i => $status) {
            $answer = $this->withToken($this->plain)->putJson('/api/v1/components/'.$component->id, ['status' => $status])->assertOk()->json('data.updated_at');

            $this->assertSame('2026-12-08T17:36:14+01:00', $answer, "update {$i}");
            $this->assertSame('2026-12-08 16:36:14', DB::table('components')->where('id', $component->id)->value('updated_at'), "update {$i}");
        }
    }

    /** The same for a mass update, such as deleting a service that holds components. */
    public function test_a_mass_update_stores_updated_at_in_utc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 16:36:14', 'UTC'));
        $group = ComponentGroup::create(['name' => 'Mail']);
        Component::create(['name' => 'IMAP', 'component_group_id' => $group->id]);
        Carbon::setTestNow(Carbon::parse('2026-12-08 16:40:00', 'UTC'));

        $group->components()->update(['component_group_id' => null]);

        $this->assertSame('2026-12-08 16:40:00', DB::table('components')->value('updated_at'));
    }
}
