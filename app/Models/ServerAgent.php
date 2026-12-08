<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Enums\ComponentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\LocalTimestamps;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

/**
 * The agent on one server: its key, its limits and what it last reported. A server is a
 * component like any other; this row only exists for components with the source "agent".
 *
 * @property array<string, mixed>|null $last
 * @property array<string, string>|null $above_since
 */
class ServerAgent extends Model
{
    use Auditable, LocalTimestamps;

    /** The measures, in the order the strip and the limits table show them. */
    public const MEASURES = ['cpu', 'ram', 'disk', 'temp'];

    protected $guarded = [];

    protected $hidden = ['key_hash', 'key_encrypted'];

    /** The key never goes into an audit line; every report rewrites the rest. */
    protected $auditIgnore = ['key_hash', 'key_encrypted', 'reported_at', 'last', 'above_since'];

    protected $casts = [
        'too_high_incident' => 'boolean',
        'show_numbers' => 'boolean',
        'stopped_status' => ComponentStatus::class,
        'last' => 'array',
        'above_since' => 'array',
        'reported_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return BelongsTo<Component, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    /** @return HasMany<ServerContainer, $this> */
    public function containers(): HasMany
    {
        return $this->hasMany(ServerContainer::class)->orderBy('name');
    }

    /** The key for the install line, or null when it was encrypted with another APP_KEY. */
    public function installKey(): ?string
    {
        try {
            return Crypt::decryptString((string) $this->key_encrypted);
        } catch (DecryptException) {
            return null;
        }
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Degraded and outage limit of one measure; null where the box was left empty. @return array{0: int|null, 1: int|null} */
    public function limits(string $measure): array
    {
        return [$this->getAttribute($measure.'_degraded'), $this->getAttribute($measure.'_outage')];
    }

    /** The agent has stopped: no report for longer than the "No report for" setting. */
    public function isSilent(?\DateTimeInterface $now = null): bool
    {
        return $this->reported_at === null
            || $this->reported_at->addMinutes(max(1, (int) $this->silent_minutes))->lt($now ?? now());
    }

    /**
     * The disk that counts: the one chosen under "Disk to watch", else the fullest.
     *
     * @param  list<array{mount: string, total: int, used: int}>  $disks
     * @return array{mount: string, total: int, used: int}|null
     */
    public function watchedDisk(array $disks): ?array
    {
        $chosen = collect($disks)->firstWhere('mount', $this->disk_mount);
        if ($chosen !== null) {
            return $chosen;
        }

        return collect($disks)->sortByDesc(fn (array $disk) => $disk['used'] / max(1, $disk['total']))->first();
    }
}
