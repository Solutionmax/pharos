<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** A server added through the admin form, and reports sent the way the agent sends them. */
trait ServerAgentHelpers
{
    /** The disks of db-01 in the mockup: / at 94%, above its 90% limit. */
    protected const FULL_DISKS = [
        ['mount' => '/', 'total' => 524288000, 'used' => 492830720],
        ['mount' => '/var/lib/mysql', 'total' => 1073741824, 'used' => 107374182],
    ];

    protected ?User $admin = null;

    protected function admin(): User
    {
        return $this->admin ??= User::factory()->create(['role' => UserRole::Admin]);
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array{0: Component, 1: string} the component and its key
     */
    protected function server(string $name = 'db-01', array $form = []): array
    {
        $this->actingAs($this->admin())->post('/admin/components', array_replace([
            'name' => $name,
            'description' => 'Database server',
            'status' => 1,
            'source' => 'agent',
            'enabled' => 1,
            'show_uptime' => 1,
        ], $form))->assertRedirect()->assertSessionHasNoErrors();

        $component = Component::where('name', $name)->firstOrFail();

        return [$component, $this->shownKey()];
    }

    /** The key of the line the last request showed once; Pharos itself only keeps its hash. */
    protected function shownKey(): string
    {
        return (string) (session('agent_key')['key'] ?? '');
    }

    /** @param  array<string, mixed>  $override */
    protected function report(string $key, array $override = []): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/agent/report', $this->payload($override));
    }

    /**
     * What the agent sends; sizes in KiB. Every number under its default limit.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    protected function payload(array $override = []): array
    {
        return array_replace([
            'v' => 1,
            'host' => 'db-01',
            'os' => 'Ubuntu 24.04.1 LTS',
            'cores' => 8,
            'uptime' => 86400,
            'cpu' => 23.4,
            'mem' => ['total' => 33554432, 'used' => 20468203],
            'disks' => [
                ['mount' => '/', 'total' => 524288000, 'used' => 262144000],
                ['mount' => '/var/lib/mysql', 'total' => 1073741824, 'used' => 107374182],
            ],
            'temp' => 54.0,
        ], $override);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    protected function container(string $name, array $override = []): array
    {
        return array_replace([
            'name' => $name,
            'image' => $name.':1.0',
            'state' => 'running',
            'health' => 'healthy',
            'restarts' => 0,
            'started' => now()->subDays(12)->getTimestamp(),
            'cpu' => 2.1,
            'mem' => 49152,
            'mem_limit' => 262144,
        ], $override);
    }
}
