<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Enums\ComponentStatus;
use App\Enums\Impact;
use App\Enums\IncidentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToStatusPage;
use App\Models\Concerns\LocalTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Incident extends Model
{
    use Auditable, BelongsToStatusPage, LocalTimestamps;

    /** Set by the postmortem mail on its own, not something a person changed. */
    protected $auditIgnore = ['postmortem_mailed_at'];

    protected $guarded = [];

    protected $casts = [
        'status' => IncidentStatus::class,
        'impact' => Impact::class,
        'pinned' => 'boolean',
        'auto_resolve' => 'boolean',
        'occurred_at' => LocalTime::class,
        'resolved_at' => LocalTime::class,
        'postmortem_published_at' => LocalTime::class,
        'postmortem_mailed_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return HasMany<IncidentUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(IncidentUpdate::class)->orderByDesc('created_at');
    }

    /** @return BelongsToMany<Component, $this> */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class)->withPivot('status');
    }

    /** The worst its components were set to, Operational without any. Not the highest value: see ComponentStatus::worst(). */
    public function worstStatus(): ComponentStatus
    {
        return ComponentStatus::worst($this->components->pluck('pivot.status')->map(fn ($status) => ComponentStatus::tryFrom((int) $status))->filter());
    }

    public function scopePublic($query)
    {
        return $query->where($query->qualifyColumn('visibility'), 'public');
    }

    public function isOpen(): bool
    {
        return $this->status !== IncidentStatus::Resolved;
    }

    /**
     * The written parts of the postmortem, an empty one left out. "What we
     * change" is one change per line.
     *
     * @return array{happened?: string, cause?: string, changes?: list<string>}
     */
    public function postmortem(): array
    {
        $changes = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $this->postmortem_changes) ?: [])));

        return array_filter([
            'happened' => trim((string) $this->postmortem_happened),
            'cause' => trim((string) $this->postmortem_cause),
            'changes' => $changes,
        ]);
    }

    /** Published and not empty: only then is it anyone's business but the admin's. */
    public function postmortemPublished(): bool
    {
        return $this->postmortem_published_at !== null && $this->postmortem() !== [];
    }

    /** The whole postmortem as one Markdown text, for the page, the feed and the mail alike. */
    public function postmortemMarkdown(): string
    {
        $parts = $this->postmortem();
        $text = [];
        foreach (['happened' => 'What happened', 'cause' => 'Root cause'] as $part => $title) {
            if (isset($parts[$part])) {
                $text[] = '### '.__($title)."\n\n".$parts[$part];
            }
        }
        if (isset($parts['changes'])) {
            $text[] = '### '.__('What we change')."\n\n".implode("\n", array_map(fn (string $line) => '- '.$line, $parts['changes']));
        }

        return implode("\n\n", $text);
    }

    /** Same rules as IncidentUpdate::messageHtml(): tags are shown, never run. */
    public function postmortemHtml(): string
    {
        return Str::markdown($this->postmortemMarkdown(), [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
    }
}
