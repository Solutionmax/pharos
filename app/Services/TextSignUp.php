<?php

namespace App\Services;

use App\Enums\TextOutcome;
use App\Models\TextRecipient;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * A visitor's number, proven with a code. What is asked for waits in the
 * visitor's own session, encrypted: the code works only for whoever asked, and
 * a number nobody confirms is stored nowhere else.
 *
 * Every number gets the same answer. For one that is known already, over a
 * limit, or refused by Twilio the visitor is asked for a code like anyone else.
 */
class TextSignUp
{
    private const SESSION = 'text_sign_up';

    public const MINUTES = 10;

    /** Guesses per code. Counted in the cache, as a session can be sent twice at once. */
    public const TRIES = 5;

    public function __construct(private TextBody $body, private TextBudget $budget, private Twilio $twilio) {}

    /** Why this number cannot sign up, or null when it can. The countries are on nobody's list, so they may be named. */
    public static function refusal(string $typed): ?string
    {
        $number = PhoneNumber::normalize($typed);

        return match (true) {
            $number === null => __('Start with the country code, for example +31 6 12345678.'),
            ! Str::startsWith($number, TextChannel::countries()) => in_array('email', Subscriptions::offered(), true)
                ? __('Numbers from this country cannot subscribe here. Email works everywhere.')
                : __('Numbers from this country cannot subscribe here.'),
            default => null,
        };
    }

    /**
     * Asks for a code. Quiet whatever happens; the code of an earlier try for
     * the same number stays good when no new one goes out.
     *
     * @param  array<string, mixed>  $preferences
     */
    public function start(string $number, array $preferences, string $ip, bool $real = true): void
    {
        $earlier = $this->pending();
        $code = $real ? $this->sendCode($number, $ip) : null;

        if ($code === null && $earlier !== null && $earlier['number'] === $number) {
            $this->remember(['preferences' => $preferences] + $earlier);

            return;
        }

        $ref = Str::random(40);
        $this->remember([
            'page' => app(PageContext::class)->id(),
            'ref' => $ref,
            'number' => $number,
            // Without a code sent, a hash that no code has.
            'hash' => $code === null ? Str::random(64) : self::hash($ref, $code),
            'preferences' => $preferences,
            'until' => now()->addMinutes(self::MINUTES)->getTimestamp(),
        ]);
    }

    /** Another code for the number that is waiting. */
    public function again(string $ip): void
    {
        $pending = $this->pending();
        if ($pending !== null) {
            $this->start($pending['number'], $pending['preferences'], $ip);
        }
    }

    /** The person this code subscribes, or null when it is not the one that was sent. */
    public function confirm(string $code): ?TextRecipient
    {
        $pending = $this->pending();
        if ($pending === null || RateLimiter::hit('text-code:'.$pending['ref'], self::MINUTES * 60) > self::TRIES
            || ! hash_equals($pending['hash'], self::hash($pending['ref'], $code))) {
            return null;
        }

        // Once: the same session sent again finds its tries used up.
        for ($i = 0; $i < self::TRIES; $i++) {
            RateLimiter::hit('text-code:'.$pending['ref'], self::MINUTES * 60);
        }
        $this->forget();

        return $this->subscribe($pending['number'], $pending['preferences']);
    }

    /** What of the number may be on screen, while a code is waited for. */
    public function masked(): ?string
    {
        $pending = $this->pending();

        return $pending === null ? null : PhoneNumber::mask($pending['number']);
    }

    public function forget(): void
    {
        request()->session()->forget(self::SESSION);
    }

    /** @param  array<string, mixed>  $preferences */
    public static function savePreferences(TextRecipient $person, array $preferences): void
    {
        $all = (bool) ($preferences['all_services'] ?? true);
        $person->forceFill(['all_services' => $all, 'component_group_id' => null])->save();
        // Asked again: a service can be hidden or gone since the form was sent.
        $person->components()->sync($all ? [] : PublicComponents::query()->whereKey($preferences['component_ids'] ?? [])->pluck('id'));
    }

    /**
     * Someone an administrator added stays as the administrator left them, switched off included.
     *
     * @param  array<string, mixed>  $preferences
     */
    private function subscribe(string $number, array $preferences): TextRecipient
    {
        return DB::transaction(function () use ($number, $preferences) {
            $columns = PhoneNumber::columns($number);
            // createOrFirst: two confirmations at once end up on one row.
            $person = TextRecipient::createOrFirst(['phone_key' => $columns['phone_key']], $columns);
            // The code came through, so a STOP of before is over.
            $person->forceFill(['stopped_at' => null]);
            $person->isChosen() ? $person->save() : self::savePreferences($person->forceFill(['enabled' => true]), $preferences);

            return $person;
        });
    }

    private function sendCode(string $number, string $ip): ?string
    {
        if (! SubscribeLimits::reserveText(PhoneNumber::key($number), $ip)) {
            return null;
        }
        $month = $this->budget->take(false, code: true);
        if ($month === null) {
            return null;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $outcome = $this->twilio->send($number, $this->body->code($code));
        // After a timeout it may still arrive, so that code has to work.
        if (in_array($outcome, [TextOutcome::Sent, TextOutcome::Unknown], true)) {
            return $code;
        }
        $this->budget->give($month, code: true);

        return null;
    }

    private static function hash(string $ref, string $code): string
    {
        return hash_hmac('sha256', 'text-code|'.$ref.'|'.$code, (string) config('app.key'));
    }

    /** @param  array<string, mixed>  $pending */
    private function remember(array $pending): void
    {
        request()->session()->put(self::SESSION, Crypt::encryptString((string) json_encode($pending)));
    }

    /** @return array{page: int, ref: string, number: string, hash: string, preferences: array<string, mixed>, until: int}|null */
    private function pending(): ?array
    {
        $stored = session(self::SESSION);
        try {
            $pending = is_string($stored) ? json_decode(Crypt::decryptString($stored), true) : null;
        } catch (DecryptException) {
            return null;
        }

        return is_array($pending) && $pending['until'] > now()->getTimestamp() && $pending['page'] === app(PageContext::class)->id()
            ? $pending : null;
    }
}
