<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Models\Concerns\LocalTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A container as the agent last saw it. It becomes a component only when someone ticks it;
 * a report never sets component_id.
 *
 * @property list<int>|null $restart_marks
 */
class ServerContainer extends Model
{
    use LocalTimestamps;

    /** Docker states that mean the container does not run. */
    public const STOPPED = ['created', 'exited', 'dead', 'removing'];

    protected $guarded = [];

    protected $casts = [
        'restart_marks' => 'array',
        'started_at' => LocalTime::class,
        'state_since' => LocalTime::class,
        'seen_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return BelongsTo<ServerAgent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(ServerAgent::class, 'server_agent_id');
    }

    /** @return BelongsTo<Component, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    /** Restarts seen in the last $seconds. */
    public function restartsWithin(int $seconds, ?\DateTimeInterface $now = null): int
    {
        $since = ($now ?? now())->getTimestamp() - $seconds;

        return count(array_filter($this->restart_marks ?? [], fn (int $at) => $at > $since));
    }

    /** Not in the agent's last report any more. */
    public function isGone(): bool
    {
        $reported = $this->agent?->reported_at;

        // Left out of a report without a list (Docker did not answer in time) is not gone.
        return $reported !== null && $this->seen_at->lt($reported) && $this->agent->dockerAnswered();
    }
}
