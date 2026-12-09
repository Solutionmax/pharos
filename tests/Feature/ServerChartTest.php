<?php

namespace Tests\Feature;

use App\Models\ServerSample;
use App\Services\ServerChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The figures above a server's chart on its edit screen. */
class ServerChartTest extends TestCase
{
    use RefreshDatabase, ServerAgentHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 25 minutes above the limit are 25 minutes on every range, not the hour or six hours they fall in. */
    public function test_time_above_the_limit_is_the_same_on_every_range(): void
    {
        Carbon::setTestNow('2026-12-08 12:02:00');
        [$server] = $this->server();
        $server->serverAgent->update(['cpu_degraded' => 80]);
        $start = Carbon::parse('2026-12-08 04:00:00');
        ServerSample::insert(array_map(fn (int $minute) => [
            'component_id' => $server->id,
            'reported_at' => $start->copy()->addMinutes($minute)->format('Y-m-d H:i:s'),
            'cpu' => $minute >= 130 && $minute < 155 ? 950 : 100,
            'ram' => 400,
        ], range(0, 479)));

        foreach (['24h', '7d', '30d'] as $range) {
            $chart = app(ServerChart::class)->build($server->serverAgent->fresh(), 'cpu', $range);
            $this->assertSame('25 m', collect($chart['figures'])->firstWhere('key', 'Above the limit')['value'], $range);
        }
    }
}
