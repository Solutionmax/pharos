<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Models\Concerns\BelongsToStatusPage;
use App\Models\Concerns\LocalTimestamps;
use App\Services\PageContext;
use App\Services\PageUrls;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A visitor who asked to be mailed about incidents. Not Auditable: the public
 * opt-in has no actor, and what an operator does to a subscriber is recorded by
 * name in the controller (removed, confirmation resent).
 *
 * @property bool $all_services
 * @property int $preferences_version
 * @property int $status_page_id
 */
class Subscriber extends Model
{
    use BelongsToStatusPage, LocalTimestamps;

    /** How long a confirmation link is good for. */
    public const CONFIRM_HOURS = 24;

    /** An address that never confirmed is forgotten after this many days. */
    public const PENDING_DAYS = 7;

    protected $guarded = [];

    protected $hidden = ['token'];

    protected $casts = [
        'all_services' => 'boolean',
        'preferences_version' => 'integer',
        'verified_at' => LocalTime::class,
        'unsubscribed_at' => LocalTime::class,
        'created_at' => LocalTime::class,
        'updated_at' => LocalTime::class,
    ];

    /** @return HasMany<SubscriberNotification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(SubscriberNotification::class);
    }

    /** Confirmed and not opted out: the only people who get incident mail. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotNull('verified_at')->whereNull('unsubscribed_at');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('verified_at');
    }

    public function isActive(): bool
    {
        return $this->verified_at !== null && $this->unsubscribed_at === null;
    }

    public function isPending(): bool
    {
        return $this->verified_at === null;
    }

    public static function freshToken(): string
    {
        return Str::random(40);
    }

    /**
     * Signed relative to the path, not the absolute URL: a proxy that terminates
     * TLS hands Laravel an http:// request for an https:// link, and an absolute
     * signature would refuse every click. The host comes from APP_URL, which is
     * what a cron-sent mail has to go on anyway.
     */
    public function confirmUrl(): string
    {
        return app(PageContext::class)->run($this->status_page_id, fn () => PageUrls::signedRoute(
            'subscribe.confirm',
            ['subscriber' => $this->id, 'token' => $this->token],
            now()->addHours(self::CONFIRM_HOURS),
        ));
    }

    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class);
    }

    public function preferencesUrl(): string
    {
        return app(PageContext::class)->run($this->status_page_id, fn () => PageUrls::signedRoute(
            'subscribe.preferences', ['subscriber' => $this->id, 'token' => $this->token],
        ));
    }

    /**
     * Where a mail sends its reader: the status page, or one incident on it.
     * For a private page a signed link with this subscriber's token, which lets
     * them in without the password (PrivatePageController::open) and stops
     * working once they leave. A forwarded mail lets in whoever holds it, the
     * way its unsubscribe link does.
     */
    public function pageUrl(?Incident $incident = null): string
    {
        return app(PageContext::class)->run($this->status_page_id, function () use ($incident) {
            if (! app(PageContext::class)->page()->is_private) {
                return $incident ? PageUrls::route('public.incident', $incident) : PageUrls::route('status');
            }

            return PageUrls::signedRoute('subscribe.open', ['subscriber' => $this->id, 'token' => $this->token]
                + ($incident ? ['incident' => $incident->id] : []));
        });
    }

    /** No expiry: the link in a mail from last year must still work. */
    public function unsubscribeUrl(): string
    {
        return app(PageContext::class)->run($this->status_page_id, fn () => PageUrls::signedRoute(
            'unsubscribe',
            ['subscriber' => $this->id, 'token' => $this->token],
        ));
    }
}
