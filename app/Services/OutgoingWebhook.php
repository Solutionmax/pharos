<?php

namespace App\Services;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Models\Check;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Incident changes enqueue immutable payloads; the minute scheduler delivers them. */
class OutgoingWebhook
{
    /** Days before a certificate expires at which destinations hear about it. */
    public const CERTIFICATE_DAYS = [14, 3];

    /** How long one run keeps sending; the scheduler starts the next a minute later. */
    public const SEND_SECONDS = 45;

    /**
     * Web cron runs the scheduler inside a request, under PHP's max_execution_time (30 s on most
     * shared hosting) and the caller's own timeout: there a run sends for half of that limit, so
     * the other tasks of the minute still start.
     */
    public static function sendSeconds(): int
    {
        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? max(5, min(self::SEND_SECONDS, intdiv($limit, 2))) : self::SEND_SECONDS;
    }

    private ?int $retryAfter = null;

    public function __construct(protected SafeHttp $safe = new SafeHttp) {}

    public function incidentChanged(Incident $incident, string $event): void
    {
        $page = app(PageContext::class)->page();
        if (! $page->is_published || $page->archived_at !== null) {
            return;
        }

        $category = self::category($incident, $event);
        $endpoints = WebhookEndpoint::where('enabled', true)->get()->filter(fn (WebhookEndpoint $e) => $e->wants($category));

        foreach ($endpoints as $endpoint) {
            $key = hash('sha256', implode(':', [$incident->id, $event, $incident->updates()->max('id') ?? 0, $incident->status->value, $incident->updated_at?->format('U.u')]));
            WebhookDelivery::firstOrCreate(['webhook_endpoint_id' => $endpoint->id, 'event_key' => $key],
                [
                    'status_page_id' => $endpoint->status_page_id,
                    'event' => $category,
                    // Read by someone else: always the installation zone.
                    'payload' => Clock::withInstallationZone(fn () => $this->payload($endpoint->format, $incident, $event)),
                    'next_attempt_at' => now(),
                ]);
        }
    }

    /**
     * Planned work: maintenance.scheduled, .started, .completed or .cancelled.
     * Only destinations that chose Maintenance receive it; ones saved before the
     * choice existed receive everything, as they always did. Each event of a window
     * goes out once, unless $again tells this time from the one before.
     */
    public function maintenanceChanged(Maintenance $maintenance, string $event, string $again = ''): void
    {
        $page = app(PageContext::class)->page();
        if (! $page->is_published || $page->archived_at !== null) {
            return;
        }

        foreach (WebhookEndpoint::where('enabled', true)->get()->filter(fn (WebhookEndpoint $e) => $e->wants('maintenance')) as $endpoint) {
            WebhookDelivery::firstOrCreate(
                ['webhook_endpoint_id' => $endpoint->id, 'event_key' => hash('sha256', 'maintenance:'.$maintenance->id.':'.$event.($again !== '' ? ':'.$again : ''))],
                [
                    'status_page_id' => $endpoint->status_page_id,
                    'event' => 'maintenance',
                    'payload' => Clock::withInstallationZone(fn () => $this->maintenancePayload($endpoint->format, $maintenance, $event)),
                    'next_attempt_at' => now(),
                ],
            );
        }
    }

    /**
     * An HTTP check's certificate came within 14 days of expiring, then within
     * 3. Each step goes out once per expiry date: the check remembers the last
     * one in tls_notice, so a renewed certificate starts over and a run every
     * minute does not repeat it.
     */
    public function certificateExpiring(Check $check): void
    {
        $expires = $check->tls_expires_at;
        if ($expires === null) {
            return;
        }
        $daysLeft = (int) floor(($expires->getTimestamp() - now()->getTimestamp()) / 86400);
        $reached = array_filter(self::CERTIFICATE_DAYS, fn (int $days) => $daysLeft <= $days);
        if ($reached === []) {
            return;
        }
        $step = min($reached);
        $date = $expires->utc()->format('Y-m-d');
        [$sentDate, $sentStep] = array_pad(explode(':', (string) $check->tls_notice, 2), 2, '');
        if ($sentDate === $date && $sentStep !== '' && (int) $sentStep <= $step) {
            return;
        }
        $page = app(PageContext::class)->page();
        if (! $page->is_published || $page->archived_at !== null) {
            return;
        }
        $check->forceFill(['tls_notice' => $date.':'.$step])->save();

        foreach (WebhookEndpoint::where('enabled', true)->get()->filter(fn (WebhookEndpoint $e) => $e->wants('certificate.expiring')) as $endpoint) {
            WebhookDelivery::firstOrCreate(
                ['webhook_endpoint_id' => $endpoint->id, 'event_key' => hash('sha256', 'certificate:'.$check->id.':'.$date.':'.$step)],
                [
                    'status_page_id' => $endpoint->status_page_id,
                    'event' => 'certificate.expiring',
                    'payload' => Clock::withInstallationZone(fn () => $this->certificatePayload($endpoint->format, $check, $daysLeft, $step)),
                    'next_attempt_at' => now(),
                ],
            );
        }
    }

    /** Which WebhookEndpoint::EVENTS entry an incident event belongs to. */
    public static function category(Incident $incident, string $event): string
    {
        if ($event === 'incident.created') {
            return 'incident.opened';
        }

        return $incident->resolved_at !== null ? 'incident.resolved' : 'incident.updated';
    }

    /** Bounded by sendSeconds(), so a run fits inside the lock and a web request's time limit. */
    public function sendPending(): int
    {
        $lock = Cache::lock('pharos:webhook-outbox', 180);
        if (! $lock->get()) {
            return 0;
        }
        $sent = 0;
        try {
            // Batches of ten until the run has used its time, so a burst does not wait minutes;
            // fresh messages before retries, so one failing destination cannot hold up the rest.
            $until = now()->addSeconds(self::sendSeconds());
            while (now()->lt($until) && ($due = WebhookDelivery::pending()->where('next_attempt_at', '<=', now())->orderBy('attempts')->oldest('id')->limit(10)->get())->isNotEmpty()) {
                foreach ($due as $delivery) {
                    $sent += app(PageContext::class)->run($delivery->status_page_id, function () use ($delivery) {
                        $page = app(PageContext::class)->page();
                        if (! $page->is_published || $page->archived_at !== null) {
                            $delivery->update(['next_attempt_at' => null, 'error' => 'Destination page is unpublished or archived']);

                            return 0;
                        }

                        $delivery->load('endpoint');
                        $endpoint = $delivery->endpoint;
                        if (! $endpoint?->enabled) {
                            $delivery->update(['next_attempt_at' => null, 'error' => 'Destination disabled or removed']);

                            return 0;
                        }
                        $delivery->increment('attempts');
                        $ok = $this->deliver($endpoint, $delivery->payload);
                        $status = $endpoint->last_status;
                        // Pushover answers 429 when the month's messages are used up: asking again
                        // does not lift that, and many refusals in a row get this server's address blocked.
                        $permanent = $status >= 400 && $status < 500 && (! in_array($status, [408, 429], true) || ($status === 429 && $endpoint->format === 'pushover'));
                        // attempts stays the number of calls made: a refusal that is final ends
                        // the retries by leaving no next attempt, not by raising the count.
                        $again = ! $ok && ! $permanent && $delivery->attempts < WebhookDelivery::MAX_ATTEMPTS;
                        $delivery->update([
                            'sent_at' => $ok ? now() : null,
                            'last_status' => $status,
                            'error' => $endpoint->last_error,
                            'next_attempt_at' => $again ? now()->addSeconds($this->retryAfter ?? min(3600, 60 * (2 ** $delivery->attempts))) : null,
                        ]);

                        return (int) $ok;
                    });
                }
            }
            WebhookDelivery::where('created_at', '<', now()->subDays(30))->where(fn ($q) => $q->whereNotNull('sent_at')->orWhere(fn ($q) => $q->failed()))->delete();
        } finally {
            $lock->release();
        }

        return $sent;
    }

    /** One fake incident, so an operator can prove the wiring before an outage does. */
    public function test(WebhookEndpoint $endpoint): bool
    {
        $incident = new Incident([
            'name' => 'Test notification from Pharos',
            'status' => IncidentStatus::Investigating,
            'impact' => 'minor',
            'occurred_at' => now(),
        ]);
        $incident->id = 0;
        $incident->setRelation('components', collect());

        return $this->deliver($endpoint, Clock::withInstallationZone(fn () => $this->payload($endpoint->format, $incident, 'incident.test')));
    }

    /** @return array<string, mixed> */
    protected function payload(string $format, Incident $incident, string $event): array
    {
        return match ($format) {
            'slack' => $this->slack($incident, $event),
            'teams' => $this->teams($incident, $event),
            'discord' => ['content' => Str::limit(($incident->resolved_at ? 'Resolved: ' : 'Incident: ').$incident->name, 1800)."\n".PageUrls::route('status'), 'allowed_mentions' => ['parse' => []]],
            'telegram' => ['text' => Str::limit($incident->status->label().': '.$incident->name, 1800)."\n".PageUrls::route('status')],
            'signal' => ['message' => Str::limit(($incident->resolved_at ? 'Resolved: ' : 'Incident: ').$incident->name, 1800)."\n".PageUrls::route('status')],
            'pushover', 'ntfy' => $this->push(
                $format,
                ($incident->resolved_at ? 'Resolved: ' : $incident->status->label().': ').$incident->name,
                implode(' · ', array_filter([$this->componentLine($incident), ucfirst($incident->impact->value).' impact', Setting::get('brand.name', 'Pharos')])),
                // The incident itself where a visitor can open it too, the page otherwise.
                $incident->id && $incident->visibility === 'public' ? PageUrls::route('public.incident', $incident) : PageUrls::route('status'),
                // Loud only when an outage begins: the phone that rings for every update gets
                // muted. A service that is merely slow is never an alarm, whatever status
                // its limit was told to show.
                $event === 'incident.created' && ! str_starts_with((string) $incident->grouping_key, 'slow:')
                    && (int) $incident->components->max('pivot.status') >= ComponentStatus::PartialOutage->value,
            ),
            default => $this->generic($incident, $event),
        };
    }

    /** @return array<string, mixed> */
    public function maintenancePayload(string $format, Maintenance $maintenance, string $event): array
    {
        $headline = match ($event) {
            'maintenance.started' => 'Maintenance started',
            'maintenance.completed' => 'Maintenance completed',
            'maintenance.cancelled' => 'Maintenance cancelled',
            default => 'Maintenance scheduled',
        };
        $when = $maintenance->starts_at->format('j M H:i').' to '.$maintenance->ends_at->format('j M H:i T');
        $affects = $maintenance->components->pluck('name')->join(', ');
        $line = Str::limit($headline.': '.$maintenance->title, 1800);
        $link = PageUrls::route('status');

        return match ($format) {
            'slack' => [
                'text' => $line,
                'blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => ':wrench: *'.$headline.'*: '.$maintenance->title]],
                    ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => implode('  ·  ', array_filter([$when, $affects !== '' ? 'Affects '.$affects : '', Setting::get('brand.name', 'Pharos')]))]]],
                ],
            ],
            'teams' => ['type' => 'message', 'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => [
                        ['type' => 'TextBlock', 'size' => 'Medium', 'weight' => 'Bolder', 'wrap' => true, 'color' => 'Accent', 'text' => $line],
                        ['type' => 'FactSet', 'facts' => array_values(array_filter([
                            ['title' => 'When', 'value' => $when],
                            $affects !== '' ? ['title' => 'Affected', 'value' => $affects] : null,
                            ['title' => 'Status page', 'value' => Setting::get('brand.name', 'Pharos')],
                        ]))],
                    ],
                ],
            ]]],
            'discord' => ['content' => $line."\n".$when."\n".$link, 'allowed_mentions' => ['parse' => []]],
            'telegram' => ['text' => $line."\n".$when."\n".$link],
            'signal' => ['message' => $line."\n".$when."\n".$link],
            'pushover', 'ntfy' => $this->push($format, $line, $when.($affects !== '' ? "\nAffects ".$affects : ''), $link),
            default => [
                'event' => $event,
                'maintenance' => [
                    'id' => $maintenance->id,
                    'title' => $maintenance->title,
                    'message' => $maintenance->message,
                    'starts_at' => $maintenance->starts_at->toIso8601String(),
                    'ends_at' => $maintenance->ends_at->toIso8601String(),
                    'components' => $maintenance->components->pluck('name')->all(),
                ],
            ],
        };
    }

    /**
     * The host, not the whole address: a check URL can carry a path or a
     * login that has no business in a chat channel.
     *
     * @return array<string, mixed>
     */
    protected function certificatePayload(string $format, Check $check, int $daysLeft, int $step): array
    {
        $component = (string) $check->component?->name;
        $host = (string) (parse_url((string) $check->target, PHP_URL_HOST) ?: '');
        $expires = $check->tls_expires_at;
        $when = $expires?->format('j M Y H:i T') ?? '';
        $left = match (true) {
            $daysLeft < 0 => __('already expired'),
            $daysLeft === 0 => __('expires within a day'),
            $daysLeft === 1 => __('1 day left'),
            default => __(':count days left', ['count' => $daysLeft]),
        };
        $line = Str::limit(__('Certificate expiring: :component', ['component' => $component]), 1800);
        $detail = implode('  ·  ', array_filter([$host, __('Expires :date', ['date' => $when]), $left]));
        $brand = Setting::get('brand.name', 'Pharos');

        return match ($format) {
            'slack' => [
                'text' => $line,
                'blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => ':lock: *'.__('Certificate expiring').'*: '.$component]],
                    ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => $detail.'  ·  '.$brand]]],
                ],
            ],
            'teams' => ['type' => 'message', 'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => [
                        ['type' => 'TextBlock', 'size' => 'Medium', 'weight' => 'Bolder', 'wrap' => true, 'color' => 'Warning', 'text' => $line],
                        ['type' => 'FactSet', 'facts' => array_values(array_filter([
                            $host !== '' ? ['title' => __('Address'), 'value' => $host] : null,
                            ['title' => __('Expires'), 'value' => $when],
                            ['title' => __('Time left'), 'value' => $left],
                            ['title' => __('Status page'), 'value' => $brand],
                        ]))],
                    ],
                ],
            ]]],
            'discord' => ['content' => $line."\n".$detail, 'allowed_mentions' => ['parse' => []]],
            'telegram' => ['text' => $line."\n".$detail],
            'signal' => ['message' => $line."\n".$detail],
            'pushover', 'ntfy' => $this->push($format, $line, $detail, PageUrls::route('status')),
            default => [
                'event' => 'certificate.expiring',
                'certificate' => [
                    'component_id' => $check->component_id,
                    'component' => $component,
                    'host' => $host,
                    'expires_at' => $expires?->toIso8601String(),
                    'days_left' => $daysLeft,
                    'threshold_days' => $step,
                ],
            ],
        };
    }

    /**
     * A push message for Pushover or ntfy: a title, a line of text and a link to
     * tap. "urgent" is ours, not theirs: deliver() turns it into the priority the
     * destination chose, so a queued message carries no credentials and no choice
     * that the operator may still change.
     *
     * @return array<string, mixed>
     */
    protected function push(string $format, string $title, string $message, string $link, bool $urgent = false): array
    {
        // Pushover takes a title of 250 and a message of 1024 characters; ntfy a message of 4096 bytes.
        $text = ['title' => Str::limit($title, 240), 'message' => Str::limit($message, 1000)];

        return $text + ($format === 'pushover' ? ['url' => $link, 'url_title' => 'Status page'] : ['click' => $link]) + ['urgent' => $urgent];
    }

    /** @return array<string, mixed> */
    public function generic(Incident $incident, string $event): array
    {
        return [
            'event' => $event,
            'incident' => [
                'id' => $incident->id,
                'name' => $incident->name,
                'status' => $incident->status->label(),
                'impact' => $incident->impact->value,
                'occurred_at' => $incident->occurred_at?->toIso8601String(),
                'resolved_at' => $incident->resolved_at?->toIso8601String(),
                'components' => $incident->components->pluck('name')->all(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function slack(Incident $incident, string $event): array
    {
        $resolved = $incident->resolved_at !== null;

        // text is the notification and the fallback; blocks are what is read.
        return [
            'text' => ($resolved ? 'Resolved: ' : 'Incident: ').$incident->name,
            'blocks' => [
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => ($resolved ? ':white_check_mark: *Resolved*: ' : ':rotating_light: *'.$incident->status->label().'*: ')
                            .$incident->name,
                    ],
                ],
                [
                    'type' => 'context',
                    'elements' => [[
                        'type' => 'mrkdwn',
                        'text' => implode('  ·  ', array_filter([
                            ucfirst($incident->impact->value).' impact',
                            $this->componentLine($incident),
                            Setting::get('brand.name', 'Pharos'),
                        ])),
                    ]],
                ],
            ],
        ];
    }

    /**
     * The Adaptive Card envelope, which is what a Teams Workflow accepts. The
     * old Office 365 connector took a MessageCard instead; that route is being
     * retired, so this deliberately targets the one with a future.
     *
     * @return array<string, mixed>
     */
    protected function teams(Incident $incident, string $event): array
    {
        $resolved = $incident->resolved_at !== null;

        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => [
                        [
                            'type' => 'TextBlock',
                            'size' => 'Medium',
                            'weight' => 'Bolder',
                            'wrap' => true,
                            'color' => $resolved ? 'Good' : 'Attention',
                            'text' => ($resolved ? 'Resolved: ' : $incident->status->label().': ').$incident->name,
                        ],
                        [
                            'type' => 'FactSet',
                            'facts' => array_values(array_filter([
                                ['title' => 'Impact', 'value' => ucfirst($incident->impact->value)],
                                $incident->components->isNotEmpty()
                                    ? ['title' => 'Affected', 'value' => $incident->components->pluck('name')->join(', ')]
                                    : null,
                                ['title' => 'Since', 'value' => $incident->occurred_at?->toDayDateTimeString() ?? 'Not set'],
                                ['title' => 'Status page', 'value' => Setting::get('brand.name', 'Pharos')],
                            ])),
                        ],
                    ],
                ],
            ]],
        ];
    }

    protected function componentLine(Incident $incident): string
    {
        return $incident->components->isEmpty()
            ? ''
            : 'Affects '.$incident->components->pluck('name')->join(', ');
    }

    /** @param array<string, mixed> $payload */
    protected function deliver(WebhookEndpoint $endpoint, array $payload): bool
    {
        $this->retryAfter = null;
        if ($endpoint->format === 'signal') {
            $payload += ['number' => $endpoint->options['number'], 'recipients' => [$endpoint->options['recipient']]];
        }
        if ($endpoint->format === 'telegram') {
            $payload['chat_id'] = $endpoint->options['chat_id'];
        }
        $headers = ['Content-Type' => 'application/json'];
        if (in_array($endpoint->format, ['pushover', 'ntfy'], true)) {
            $urgent = (bool) ($payload['urgent'] ?? false);
            unset($payload['urgent']);
            $choice = $urgent ? (string) ($endpoint->options['priority'] ?? '') : '';
            if ($endpoint->format === 'pushover') {
                $payload += ['token' => $endpoint->options['token'], 'user' => $endpoint->options['user'], 'priority' => WebhookEndpoint::PUSHOVER_PRIORITIES[$choice] ?? 0];
                if ($payload['priority'] === 2) {
                    // An emergency without these two is refused by Pushover.
                    [$payload['retry'], $payload['expire']] = WebhookEndpoint::PUSHOVER_REPEATS[$endpoint->options['repeat'] ?? ''] ?? WebhookEndpoint::PUSHOVER_REPEATS['5m'];
                }
            } else {
                $payload += ['topic' => $endpoint->options['topic'], 'priority' => WebhookEndpoint::NTFY_PRIORITIES[$choice] ?? WebhookEndpoint::NTFY_PRIORITIES['default']];
                if (($endpoint->options['token'] ?? '') !== '') {
                    $headers['Authorization'] = 'Bearer '.$endpoint->options['token'];
                }
            }
        }
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);

        // Only the generic shape is signed. Slack and Teams drop unknown headers,
        // and their URL is the credential in the first place. Signed when sent,
        // not when queued: the timestamp is that of this attempt.
        if ($endpoint->format === 'generic') {
            $headers += WebhookSecret::headers($body, app(WebhookSecret::class)->ensure(), now()->getTimestamp());
        }

        if ($endpoint->format === 'signal') {
            $headers['Authorization'] = 'Bearer '.$endpoint->options['token'];
        }

        try {
            // Vetted again here, not only when the endpoint was saved: a name can
            // be re-pointed at the metadata service in between (DNS rebinding).
            // Private networks only for a destination an installation administrator
            // saved, or while page editors are allowed them (PrivateTargets).
            $request = PrivateTargets::allowed((bool) $endpoint->allow_private) ? $this->safe->toOwn($endpoint->url) : $this->safe->toPublic($endpoint->url);
            $response = $request->timeout(5)->connectTimeout(5)->withHeaders($headers)
                ->withBody($body, 'application/json')->post($endpoint->url);

            $successful = $response->successful() && ($endpoint->format !== 'telegram' || $response->json('ok') === true)
                && ($endpoint->format !== 'pushover' || $response->json('status') === 1);
            $retry = $endpoint->format === 'telegram'
                ? ($response->json('parameters.retry_after') ?? $response->header('Retry-After'))
                : $response->header('Retry-After');
            if ($retry !== '') {
                $seconds = is_numeric($retry) ? (int) $retry : max(0, (strtotime($retry) ?: time()) - time());
                $this->retryAfter = min(86400, max(60, $seconds));
            }
            $endpoint->forceFill([
                'last_status' => $response->status(),
                // The status is what diagnoses it. The body is the receiver's,
                // could be anything, and would be stored and shown in the admin.
                'last_error' => $successful ? null : ($response->successful() ? ($endpoint->format === 'pushover' ? 'Pushover rejected the message.' : 'Telegram rejected the message.') : "HTTP {$response->status()}"),
                'last_attempt_at' => now(),
            ])->save();

            return $successful;
        } catch (\Throwable $e) {
            Log::warning('Outgoing webhook failed', ['endpoint' => $endpoint->id, 'type' => get_class($e)]);

            $endpoint->forceFill([
                'last_status' => null,
                'last_error' => match (true) {
                    str_contains($e->getMessage(), 'never allowed') => 'Destination is never allowed.',
                    str_contains($e->getMessage(), 'private or local network') => 'Destination is on a private network, which page editors may not use.',
                    default => 'Connection failed; check the address, DNS, TLS and receiver.',
                },
                'last_attempt_at' => now(),
            ])->save();

            return false;
        }
    }
}
