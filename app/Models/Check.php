<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\LocalTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Check extends Model
{
    use Auditable, LocalTimestamps;

    /** Columns the check runner and delivery code touch on their own. */
    protected $auditIgnore = ['last_run_at', 'consecutive_failures', 'consecutive_successes', 'last_status', 'last_error', 'next_run_at', 'tls_notice'];

    protected $guarded = [];

    protected $attributes = [
        'interval_seconds' => 60,
        'retries' => 2,
        'timeout_seconds' => 10,
        'consecutive_failures' => 0,
        'consecutive_successes' => 0,
        'enabled' => true,
        'slow_runs' => 3,
        'slow_status' => ComponentStatus::PerformanceIssues,
    ];

    protected $casts = [
        'type' => CheckType::class,
        'tls_expires_at' => LocalTime::class,
        'enabled' => 'boolean',
        'slow_status' => ComponentStatus::class,
        // Saved by an installation administrator: may reach private networks.
        'allow_private' => 'boolean',
        'last_run_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return BelongsTo<Component, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    /** @return BelongsToMany<ProbeLocation, $this> */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(ProbeLocation::class, 'check_probe_location');
    }

    /** Due when it has never run, or the interval has elapsed. */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        if (! $this->enabled) {
            return false;
        }
        // A server whose agent never reported, or a job that never called in, has
        // nothing to judge yet: judged from creation, a new heartbeat was an outage
        // with a public incident before the job could call even once.
        if ($this->last_run_at === null) {
            return ! in_array($this->type, [CheckType::Agent, CheckType::Heartbeat], true);
        }
        $now ??= now();

        // The scheduler ticks once a minute and never at the same second twice, so
        // the interval counts from the minute the last run fell in. Counted from the
        // exact second, a tick that starts a moment earlier than the one before it
        // finds the check not yet due and leaves that minute unmeasured.
        return $this->last_run_at->copy()->startOfMinute()->addSeconds($this->interval_seconds) <= $now;
    }
}
