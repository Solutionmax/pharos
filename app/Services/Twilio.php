<?php

namespace App\Services;

use App\Enums\TextOutcome;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * The two calls Pharos makes to Twilio, with the page's own account: look the
 * sender number up when the settings are saved, and send a text. Through
 * SafeHttp, with a bound on time and on the answer. Nothing of a number, a
 * text or the token is logged, and no exception with the address in it leaves.
 */
class Twilio
{
    public const BASE = 'https://api.twilio.com/2010-04-01/Accounts/';

    public const SID = '/^AC[0-9a-fA-F]{32}$/';

    private const TIMEOUT = 8;

    private const MAX_ANSWER_BYTES = 65536;

    /** "Attempt to send to unsubscribed recipient". */
    private const STOPPED = 21610;

    /** curl errors from before anything was sent: no address, no connection, no TLS. */
    private const NEVER_LEFT = [5, 6, 7, 35, 60];

    private ?int $lastError = null;

    public function __construct(private SafeHttp $safe) {}

    /** Twilio's own number for what it said last, for the outbox; it holds nothing of the text. */
    public function lastError(): ?int
    {
        return $this->lastError;
    }

    /**
     * One read only request that proves the SID, the token and the number.
     *
     * @return array<string, string> the field that is wrong, with why; empty when all is well
     */
    public function problems(string $sid, string $token, string $from): array
    {
        $silent = ['text_sid' => __('Twilio did not answer. Try again in a moment.')];
        try {
            $url = self::BASE.$sid.'/IncomingPhoneNumbers.json';
            $response = $this->request($url, $sid, $token)->get($url, ['PhoneNumber' => $from]);
        } catch (\Throwable $e) {
            Log::warning('Twilio account check failed', ['type' => get_class($e)]);

            return $silent;
        }

        if (in_array($response->status(), [401, 403, 404], true)) {
            return ['text_token' => __('Twilio does not accept this Account SID with this auth token.')];
        }
        if (! $response->successful() || ! is_array($response->json('incoming_phone_numbers'))) {
            return $silent;
        }

        $number = collect($response->json('incoming_phone_numbers'))->firstWhere('phone_number', $from);

        return match (true) {
            $number === null => ['text_from' => __('This number is not on that Twilio account.')],
            data_get($number, 'capabilities.sms') !== true => ['text_from' => __('This Twilio number cannot send texts.')],
            default => [],
        };
    }

    public function send(string $to, string $body): TextOutcome
    {
        $sid = TextChannel::sid();
        $token = TextChannel::token();
        if (preg_match(self::SID, $sid) !== 1 || $token === '' || TextChannel::from() === '') {
            return TextOutcome::Refused;
        }

        $url = self::BASE.$sid.'/Messages.json';
        try {
            $request = $this->request($url, $sid, $token)->asForm();
        } catch (\RuntimeException) {
            return TextOutcome::NotSent;
        }

        try {
            return $this->outcome($request->post($url, ['To' => $to, 'From' => TextChannel::from(), 'Body' => $body]));
        } catch (\Throwable $e) {
            // Only the type: the message of a failed connection quotes the address, with the account in it.
            Log::warning('Text message call failed', ['type' => get_class($e)]);

            return $this->neverLeft($e) ? TextOutcome::NotSent : TextOutcome::Unknown;
        }
    }

    private function outcome(Response $response): TextOutcome
    {
        $code = $response->json('code');
        $this->lastError = is_int($code) ? $code : null;

        if ($response->successful()) {
            return TextOutcome::Sent;
        }
        if ($this->lastError === self::STOPPED) {
            return TextOutcome::Stopped;
        }

        Log::warning('Twilio refused a text message', ['status' => $response->status(), 'code' => $this->lastError]);

        return match (true) {
            $response->status() === 429 => TextOutcome::NotSent,
            $response->clientError() => TextOutcome::Refused,
            default => TextOutcome::Unknown,
        };
    }

    private function neverLeft(\Throwable $e): bool
    {
        $cause = $e instanceof ConnectionException ? $e->getPrevious() : null;

        if (! $cause instanceof ConnectException) {
            return false;
        }
        $context = $cause->getHandlerContext();

        // pretransfer_time is when the request itself started; nought means it never did.
        return in_array($context['errno'] ?? null, self::NEVER_LEFT, true) || (float) ($context['pretransfer_time'] ?? 1) === 0.0;
    }

    /** @throws \RuntimeException when api.twilio.com does not resolve to a public address */
    private function request(string $url, string $sid, string $token): PendingRequest
    {
        return $this->safe->toPublic($url)->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)
            ->withOptions(TransferLimits::options(self::MAX_ANSWER_BYTES, self::TIMEOUT))
            ->withBasicAuth($sid, $token)->acceptJson();
    }
}
