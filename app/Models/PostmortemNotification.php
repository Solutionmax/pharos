<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Models\Concerns\BelongsToStatusPage;
use App\Models\Concerns\LocalTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One postmortem mail owed to one subscriber about one incident.
 *
 * @property int $status_page_id
 */
class PostmortemNotification extends Model
{
    use BelongsToStatusPage, LocalTimestamps;

    protected $guarded = [];

    protected $casts = [
        'sent_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return BelongsTo<Subscriber, $this> */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function scopeDue(Builder $query, int $maxAttempts): Builder
    {
        return $query->whereNull('sent_at')->where('attempts', '<', $maxAttempts);
    }
}
