<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One call to a destination. attempts counts the calls that were made; a delivery
 * that will not be tried again has no next_attempt_at. Rows from before 1.5 were
 * marked by attempts reaching MAX_ATTEMPTS, which still means the same.
 *
 * @property int $status_page_id
 */
class WebhookDelivery extends Model
{
    public const MAX_ATTEMPTS = 6;

    protected $guarded = [];

    /** Delivered, or not, but never asked again. */
    public function gaveUp(): bool
    {
        return $this->sent_at === null && ($this->next_attempt_at === null || $this->attempts >= self::MAX_ATTEMPTS);
    }

    /** @param  Builder<WebhookDelivery>  $query */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('sent_at')->where('attempts', '<', self::MAX_ATTEMPTS)->whereNotNull('next_attempt_at');
    }

    /** @param  Builder<WebhookDelivery>  $query */
    public function scopeFailed(Builder $query): void
    {
        $query->whereNull('sent_at')->where(fn (Builder $q) => $q->where('attempts', '>=', self::MAX_ATTEMPTS)->orWhereNull('next_attempt_at'));
    }

    protected $casts = ['payload' => 'encrypted:array', 'sent_at' => 'datetime', 'next_attempt_at' => 'datetime'];

    /** @return BelongsTo<WebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }
}
