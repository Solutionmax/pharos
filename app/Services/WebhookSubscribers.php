<?php

namespace App\Services;

use App\Models\Subscriber;
use Illuminate\Support\Str;

/**
 * A webhook as a subscriber: the subscriber's own system, at an https address
 * a visitor typed. It is subscribed the way a person is, with one difference
 * in the proof: instead of a link in a mail, Pharos makes a signed test call
 * that carries a code, and only an answer with that code confirms it.
 *
 * The test call also hands over the signing secret, once. Only the receiver
 * sees it, so whoever filled in the form learns nothing they could forge
 * calls with unless the address is theirs.
 */
class WebhookSubscribers
{
    /** The longest address the form takes. */
    public const MAX_URL = 500;

    /** Test calls per sign up, one per pharos:notify run, before giving up. */
    public const CONFIRM_ATTEMPTS = 3;

    /** Test calls in one run, all pages together. */
    public const CONFIRM_BATCH = 20;

    public function __construct(protected WebhookSubscriberDelivery $delivery) {}

    /**
     * Finds an address again without decrypting every row, and without the
     * table holding it readable: a keyed hash, like the sign up limits use.
     */
    public static function key(string $url): string
    {
        return hash_hmac('sha256', 'webhook|'.trim($url), (string) config('app.key'));
    }

    /** The code the test call carries. Follows the token, so a new sign up voids the old code. */
    public static function code(Subscriber $subscriber): string
    {
        return substr(hash_hmac('sha256', 'webhook-confirm|'.$subscriber->token, (string) config('app.key')), 0, 32);
    }

    /**
     * The public sign up. Quiet whatever happens: the caller answers with the
     * same sentence and in the same time for a new, a known or a limited address.
     *
     * @param  array<string, mixed>  $preferences
     */
    public function signUp(string $url, array $preferences, string $ip): void
    {
        $url = trim($url);
        $key = self::key($url);
        $subscriber = Subscriber::where('channel', 'webhook')->where('webhook_key', $key)->first();

        // Confirmed and receiving: nothing to prove again, and saying so would tell who subscribed.
        if ($subscriber?->isActive()) {
            return;
        }

        // Over a limit: nothing new, so the code of a call already on its way stays good.
        if (! SubscribeLimits::reserve($key, 'webhook', $ip)) {
            return;
        }

        $subscriber ??= new Subscriber(['channel' => 'webhook', 'webhook_key' => $key, 'created_ip' => $ip]);
        $subscriber->webhook_url = $url;
        $this->startConfirmation($subscriber);
        SubscriberPreferences::save($subscriber, $preferences);
    }

    /**
     * A new round of proof: a new token (the old code and links die), a new
     * secret, and a test call at the next run.
     */
    public function startConfirmation(Subscriber $subscriber): void
    {
        $subscriber->forceFill([
            'token' => Subscriber::freshToken(),
            'webhook_secret' => Str::random(32),
            'webhook_failures' => 0,
            'webhook_error' => null,
            'confirm_due_at' => now(),
        ])->save();
    }

    /**
     * Makes the test calls that are due, on every page. Returns [confirmed, failed].
     *
     * @return array{0: int, 1: int}
     */
    public function confirmDue(): array
    {
        $confirmed = 0;
        $failed = 0;
        $due = Subscriber::withoutGlobalScope('status_page')->where('channel', 'webhook')
            ->whereNotNull('confirm_due_at')->where('confirm_due_at', '<=', now())
            ->orderBy('confirm_due_at')->limit(self::CONFIRM_BATCH)->get();

        foreach ($due as $row) {
            $result = app(PageContext::class)->run($row->status_page_id, fn () => $this->confirm($row));
            if ($result !== null) {
                $result ? $confirmed++ : $failed++;
            }
        }

        return [$confirmed, $failed];
    }

    /** True when the answer carried the code, false when not, null when no call was made. */
    protected function confirm(Subscriber $subscriber): ?bool
    {
        $page = app(PageContext::class)->page();
        // Switched off, or a page nobody can see: no call, and none owed any more.
        if (! Subscriptions::on('webhook') || ! $page->is_published || $page->archived_at !== null) {
            $subscriber->forceFill(['confirm_due_at' => null])->save();

            return null;
        }

        $code = self::code($subscriber);
        try {
            $response = $this->delivery->post($subscriber, [
                'event' => 'subscription.confirm',
                'code' => $code,
                'secret' => (string) $subscriber->webhook_secret,
                'page' => ['name' => $page->name, 'url' => PageUrls::route('status')],
                'subscription' => $this->delivery->links($subscriber),
            ]);
            $reason = match (true) {
                ! $response->successful() => "HTTP {$response->status()}",
                trim($response->body()) !== $code && $response->json('code') !== $code => 'The answer did not carry the code.',
                default => null,
            };
        } catch (\RuntimeException $e) {
            $reason = $e->getMessage();
        }

        if ($reason === null) {
            $subscriber->forceFill([
                'verified_at' => $subscriber->verified_at ?? now(),
                'unsubscribed_at' => null,
                'paused_at' => null,
                'webhook_failures' => 0,
                'webhook_error' => null,
                'confirm_due_at' => null,
            ])->save();

            return true;
        }

        $failures = $subscriber->webhook_failures + 1;
        $subscriber->forceFill([
            'webhook_failures' => $failures,
            'webhook_error' => mb_substr($reason, 0, 255),
            'confirm_due_at' => $failures >= self::CONFIRM_ATTEMPTS ? null : now()->addMinute(),
        ])->save();

        return false;
    }

    public function resume(Subscriber $subscriber): void
    {
        $subscriber->forceFill(['paused_at' => null, 'webhook_failures' => 0, 'webhook_error' => null])->save();
    }
}
