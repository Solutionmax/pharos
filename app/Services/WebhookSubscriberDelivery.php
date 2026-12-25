<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\Subscriber;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * One signed call to a webhook subscriber. The address was typed by a visitor,
 * so it goes through SafeHttp only (public addresses, the vetted address pinned,
 * no redirects), with a bound on time and on the size of the answer. Calls that
 * fail in a row are counted on the subscriber; at PAUSE_AFTER the address is
 * paused until an admin resumes it.
 *
 * The payloads are the generic format of the outgoing webhook, with the update
 * that was posted and the subscriber's own links to leave or choose services.
 */
class WebhookSubscriberDelivery
{
    /** Failed calls in a row after which a confirmed address is paused. */
    public const PAUSE_AFTER = 10;

    /** Seconds a call may take, connecting included. */
    public const TIMEOUT = 5;

    /** The most of an answer that is read; a longer one is a failure. */
    public const MAX_ANSWER_BYTES = 65536;

    public function __construct(protected SafeHttp $safe = new SafeHttp) {}

    /**
     * Delivers a payload to a confirmed subscriber.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws \RuntimeException with a short reason that is safe to store and show
     */
    public function send(Subscriber $subscriber, array $payload): void
    {
        try {
            $response = $this->post($subscriber, $payload);
            if (! $response->successful()) {
                throw new \RuntimeException("HTTP {$response->status()}");
            }
        } catch (\RuntimeException $e) {
            $this->failed($subscriber, $e->getMessage());
            throw $e;
        }

        if ($subscriber->webhook_failures !== 0 || $subscriber->webhook_error !== null) {
            $subscriber->forceFill(['webhook_failures' => 0, 'webhook_error' => null])->save();
        }
    }

    /**
     * One signed POST, signed when sent so the timestamp is that of this call.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws \RuntimeException with a short reason when the call could not be made
     */
    public function post(Subscriber $subscriber, array $payload): Response
    {
        $url = (string) $subscriber->webhook_url;
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type' => 'application/json']
            + WebhookSecret::headers($body, (string) $subscriber->webhook_secret, now()->getTimestamp());

        try {
            // Vetted at every call, not when subscribing: a name can be pointed elsewhere in between.
            $request = $this->safe->toPublic($url);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(str_contains($e->getMessage(), 'Could not resolve') ? 'The address does not resolve.' : 'The address is not a public one.');
        }

        try {
            $response = $request->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)
                ->withOptions(TransferLimits::options(self::MAX_ANSWER_BYTES, self::TIMEOUT))
                ->withHeaders($headers)->withBody($body, 'application/json')->post($url);
        } catch (\Throwable $e) {
            // The message of a failed connection quotes the address, and with it any token in it.
            Log::warning('Webhook subscriber call failed', ['subscriber' => $subscriber->id, 'type' => get_class($e)]);

            throw new \RuntimeException('Could not connect. Check the address, DNS, TLS and that the receiver is running.');
        }

        if (strlen($response->body()) > self::MAX_ANSWER_BYTES) {
            throw new \RuntimeException('The answer was too long.');
        }

        return $response;
    }

    /** @return array<string, mixed> */
    public function incidentPayload(IncidentUpdate $update, Subscriber $subscriber): array
    {
        $incident = $update->incident;
        $first = ! $incident->updates()->where('id', '<', $update->id)->exists();

        return Clock::withInstallationZone(function () use ($update, $incident, $first, $subscriber) {
            $payload = app(OutgoingWebhook::class)->generic($incident, $first ? 'incident.created' : 'incident.updated');
            $payload['incident']['components'] = $this->publicNames($incident->components->modelKeys());

            return $payload + [
                'update' => [
                    'id' => $update->id,
                    'status' => $update->status->label(),
                    'message' => (string) $update->message,
                    'created_at' => $update->created_at?->toIso8601String(),
                ],
                'subscription' => $this->links($subscriber),
            ];
        });
    }

    /**
     * A published postmortem, in the fields the API gives it, with where to read it.
     *
     * @return array<string, mixed>
     */
    public function postmortemPayload(Incident $incident, Subscriber $subscriber): array
    {
        return Clock::withInstallationZone(function () use ($incident, $subscriber) {
            $payload = app(OutgoingWebhook::class)->generic($incident, 'incident.postmortem');
            $payload['incident']['components'] = $this->publicNames($incident->components->modelKeys());
            $written = $incident->postmortem();

            return $payload + [
                'postmortem' => [
                    'published_at' => $incident->postmortem_published_at?->toIso8601String(),
                    'what_happened' => $written['happened'] ?? null,
                    'root_cause' => $written['cause'] ?? null,
                    'what_we_change' => $written['changes'] ?? [],
                    'url' => PageUrls::route('public.incident', $incident).'#postmortem',
                ],
                'subscription' => $this->links($subscriber),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function maintenancePayload(Maintenance $maintenance, Subscriber $subscriber): array
    {
        return Clock::withInstallationZone(function () use ($maintenance, $subscriber) {
            $payload = app(OutgoingWebhook::class)->maintenancePayload('generic', $maintenance, 'maintenance.scheduled');
            $payload['maintenance']['components'] = $this->publicNames($maintenance->components->modelKeys());

            return $payload + ['subscription' => $this->links($subscriber)];
        });
    }

    /** @return array{unsubscribe_url: string, preferences_url: string} */
    public function links(Subscriber $subscriber): array
    {
        return ['unsubscribe_url' => $subscriber->unsubscribeUrl(), 'preferences_url' => $subscriber->preferencesUrl()];
    }

    /**
     * A service the page hides is nobody's business outside the team.
     *
     * @param  array<int, int>  $ids
     * @return list<string>
     */
    protected function publicNames(array $ids): array
    {
        return array_values(PublicComponents::query()->whereIn('id', $ids)->orderBy('position')->orderBy('id')->pluck('name')->all());
    }

    protected function failed(Subscriber $subscriber, string $reason): void
    {
        $failures = $subscriber->webhook_failures + 1;
        $pause = $failures >= self::PAUSE_AFTER && $subscriber->isActive();
        $subscriber->forceFill(['webhook_failures' => $failures, 'webhook_error' => mb_substr($reason, 0, 255)] + ($pause ? ['paused_at' => now()] : []))->save();

        if ($pause) {
            Log::info('Webhook subscriber paused after failed deliveries', ['subscriber' => $subscriber->id, 'failures' => $failures]);
        }
    }
}
