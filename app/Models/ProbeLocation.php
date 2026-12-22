<?php

namespace App\Models;

use App\Enums\CheckType;
use App\Models\Concerns\BelongsToStatusPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** @property int|null $owner_id Issuing user; null credentials are never authorized. */
class ProbeLocation extends Model
{
    use BelongsToStatusPage;

    /** What a location can announce, in the header Pharos-Probe-Features. */
    public const FEATURES = ['request', 'ping'];

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected $casts = ['owner_id' => 'integer', 'enabled' => 'boolean', 'last_seen_at' => 'datetime'];

    /** Always resolve current owner rights and lifecycle; no cached relation can authorize a credential. */
    public function canProbe(): bool
    {
        $page = StatusPage::find($this->status_page_id);

        return $this->enabled && $page !== null && $page->archived_at === null
            && $this->owner_id !== null && (User::find($this->owner_id)?->canAdministerPage($this->status_page_id) ?? false);
    }

    /** What this location says it can do, out of what we know of. */
    public function rememberFeatures(string $announced): void
    {
        $features = implode(',', array_intersect(self::FEATURES, array_map('trim', explode(',', $announced)))) ?: null;
        if ($this->features !== $features) {
            $this->update(['features' => $features]);
        }
    }

    /**
     * Why this location gets no jobs for this check, or null. It has no vote on it then: an
     * older Pharos would ignore the options and report a wrong result. One that never called
     * in may well be able to, so that one is waited for like any other.
     */
    public function obstacle(Check $check): ?string
    {
        $features = $this->last_seen_at === null ? self::FEATURES : explode(',', (string) $this->features);

        return match (true) {
            ! $check->hasRequestOptions() && $check->type !== CheckType::Ping => null,
            // Every release that knows about ping checks knows about request options as well.
            ! in_array('request', $features, true) => __('Not checked from here: this location needs Pharos 1.6 or later.'),
            $check->type === CheckType::Ping => in_array('ping', $features, true) ? null : __('Not checked from here: the server there cannot send pings.'),
            ! $check->requestIsReadable() => __('The saved request options cannot be read any more. Type the header values and the body again.'),
            ! $this->mayHaveValuesOf($check) => __('Not checked from here: this location belongs to someone else than the one who saved the header value.'),
            default => null,
        };
    }

    /**
     * Whoever holds the credential of a location reads its jobs, header values included. So they
     * only go to a location of an installation administrator, or of the one who typed them all.
     */
    public function mayHaveValuesOf(Check $check): bool
    {
        return collect($check->request_headers ?? [])->every(fn (array $header) => $this->owner_id !== null && ($header['by'] ?? null) === $this->owner_id)
            || (User::find($this->owner_id)?->isAdmin() ?? false);
    }

    /** @return BelongsToMany<Check, $this> */
    public function checks(): BelongsToMany
    {
        return $this->belongsToMany(Check::class, 'check_probe_location');
    }
}
