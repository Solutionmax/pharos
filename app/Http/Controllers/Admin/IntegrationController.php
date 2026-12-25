<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Component;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Audit;
use App\Services\OutgoingWebhook;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\PrivateTargets;
use App\Services\SafeHttp;
use App\Services\WebhookSecret;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IntegrationController extends Controller
{
    /** The old single screen. Bookmarks and links from older mails land on the part they meant. */
    public function index(Request $request)
    {
        $query = $request->query();
        $target = match (true) {
            (bool) array_intersect(array_keys($query), ['delivery_endpoint', 'delivery_channel', 'delivery_status', 'deliveries_page']) => 'admin.integrations.log',
            array_key_exists('tokens_page', $query) => 'admin.integrations.tokens',
            array_key_exists('heartbeats_page', $query) => 'admin.integrations.in',
            default => 'admin.integrations.out',
        };

        return redirect()->to(PageUrls::route($target, $query));
    }

    /** Send out: destinations that tell your team. */
    public function out(Request $request)
    {
        return $this->outView($request);
    }

    /**
     * The signing secret is masked on every load. Seeing it takes a request of
     * its own, which the audit log records. The screen asks for JSON; without
     * JavaScript the form post renders the screen with the secret in it.
     */
    public function revealSecret(Request $request, WebhookSecret $secrets)
    {
        $secret = $secrets->get();
        abort_if($secret === null, 404);
        Audit::record('webhook_secret.revealed');

        if ($request->wantsJson()) {
            return response()->json(['secret' => $secret])->header('Cache-Control', 'no-store');
        }

        return $this->outView($request, $secret);
    }

    protected function outView(Request $request, ?string $revealed = null)
    {
        $pageId = app(PageContext::class)->id();
        // The words in the admin's language; addresses and links stay as they are.
        $words = fn ($value) => is_string($value) && ! preg_match('~^https?://~', $value) ? __($value) : $value;
        $profiles = array_map(fn (array $profile) => array_map(fn ($value) => is_array($value) ? array_map($words, $value) : $words($value), $profile), config('integrations.destinations'));
        $format = old('format', $request->query('destination', 'slack'));
        $format = is_string($format) && isset($profiles[$format]) ? $format : 'slack';
        $secret = $request->user()->canAdministerPage($pageId) ? app(WebhookSecret::class)->get() : null;

        return view('admin.integrations.out', $this->common($request) + [
            'destinationProfiles' => $profiles,
            'selectedFormat' => $format,
            'endpoints' => WebhookEndpoint::orderBy('id')->paginate(5, ['*'], 'endpoints_page')->withQueryString()->fragment('destinations'),
            'endpointCount' => WebhookEndpoint::count(),
            'webhookSecretMask' => $secret !== null ? WebhookSecret::mask($secret) : null,
            'webhookSecretRevealed' => $secret !== null ? $revealed : null,
        ]);
    }

    /** Bring in: what keeps components up to date without a person. */
    public function in(Request $request)
    {
        $pageId = app(PageContext::class)->id();
        $components = Component::with(['check', 'group'])->orderBy('position')->orderBy('id')->get();

        return view('admin.integrations.in', $this->common($request) + [
            'components' => $components,
            'manualComponents' => $components->filter(fn ($component) => $component->enabled && ! $component->check?->enabled)->values(),
            'writeTokens' => $request->user()->canAdministerPage($pageId)
                ? ApiToken::where('status_page_id', $pageId)->where('scope', 'write')->orderBy('name')->get(['id', 'name']) : collect(),
            'heartbeats' => Component::whereHas('check', fn ($q) => $q->where('type', 'heartbeat'))
                ->with('check')->orderBy('id')->paginate(5, ['*'], 'heartbeats_page')->withQueryString()->fragment('heartbeats'),
        ]);
    }

    /** API tokens: page administrators issue and revoke; everyone else is told who can. */
    public function tokens(Request $request)
    {
        $pageId = app(PageContext::class)->id();
        $canAdminister = $request->user()->canAdministerPage($pageId);

        return view('admin.integrations.tokens', $this->common($request) + [
            'tokens' => $canAdminister
                ? ApiToken::with('user:id,name')->where('status_page_id', $pageId)->orderByDesc('id')->paginate(10, ['*'], 'tokens_page')->withQueryString()
                : null,
            'newToken' => $canAdminister && session('new_token_page') === $pageId ? session('new_token') : null,
        ]);
    }

    /** Delivery log: every message sent to a destination of this page, and what came back. */
    public function log(Request $request)
    {
        $pageId = app(PageContext::class)->id();
        $filters = $request->validate([
            'delivery_endpoint' => ['nullable', 'integer'],
            'delivery_channel' => ['nullable', Rule::in(array_keys(WebhookEndpoint::FORMATS))],
            'delivery_status' => ['nullable', Rule::in(['delivered', 'pending', 'failed'])],
        ]);
        $owned = fn () => WebhookDelivery::where('status_page_id', $pageId)
            ->whereHas('endpoint', fn ($q) => $q->where('status_page_id', $pageId));
        $deliveries = $owned()
            ->when($filters['delivery_endpoint'] ?? null, fn ($q, $id) => $q->where('webhook_endpoint_id', $id))
            ->when($filters['delivery_channel'] ?? null, fn ($q, $format) => $q->whereHas('endpoint', fn ($e) => $e->where('format', $format)));
        match ($filters['delivery_status'] ?? '') {
            'delivered' => $deliveries->whereNotNull('sent_at'),
            'pending' => $deliveries->pending(),
            'failed' => $deliveries->failed(),
            default => null,
        };
        $week = now()->subDays(7);

        return view('admin.integrations.log', $this->common($request) + [
            'deliveryFilters' => $filters,
            'deliveryEndpoints' => WebhookEndpoint::orderBy('label')->get(['id', 'label']),
            'deliveries' => $deliveries->with('endpoint')->latest('id')->paginate(10, ['*'], 'deliveries_page')->withQueryString(),
            'counters' => [
                'delivered' => $owned()->whereNotNull('sent_at')->where('sent_at', '>=', $week)->count(),
                'pending' => $owned()->pending()->count(),
                'failed' => $owned()->failed()->where('created_at', '>=', $week)->count(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    protected function common(Request $request): array
    {
        $pageId = app(PageContext::class)->id();

        return [
            'canEditIntegrations' => $request->user()->canEditPage($pageId),
            'canAdministerIntegrations' => $request->user()->canAdministerPage($pageId),
            'contextPage' => app(PageContext::class)->page(),
        ];
    }

    public function storeToken(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'scope' => ['sometimes', Rule::in(['read', 'write'])]]);

        [$token, $plain] = ApiToken::issue($data['name'], $request->user(), app(PageContext::class)->id(), $data['scope'] ?? 'read');

        // Passed through the session because it is the only moment it exists in
        // plaintext; only a hash is stored.
        return redirect()->to(PageUrls::route('admin.integrations.tokens'))->with(['new_token' => $plain, 'new_token_page' => app(PageContext::class)->id()]);
    }

    public function destroyToken(ApiToken $token)
    {
        abort_unless((int) $token->status_page_id === app(PageContext::class)->id(), 404);
        $name = $token->name;
        $token->delete();

        return redirect()->to(PageUrls::route('admin.integrations.tokens'))
            ->with('status', __('Token ":name" revoked. Anything using it stops working now.', ['name' => $name]));
    }

    public function storeEndpoint(Request $request, SafeHttp $safe)
    {
        $mayUsePrivate = PrivateTargets::mayChoose($request->user());
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            // http allowed on purpose: an n8n on the same LAN is the common case.
            // This machine and link-local are not: 169.254.169.254 hands out cloud
            // credentials to whoever asks, and a webhook must never be the one asking.
            'url' => ['bail', 'exclude_if:format,telegram,pushover', 'required', 'url:http,https', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($safe, $mayUsePrivate) {
                if (($ip = $safe->forbiddenAddress($value)) !== null) {
                    $fail(__('That address resolves to :ip, which Pharos will never send to.', ['ip' => $ip]));
                } elseif (! $mayUsePrivate && ($host = PrivateTargets::host('http', $value)) !== null && ($problem = PrivateTargets::problem($host)) !== null) {
                    // A page editor's destination stays on the public internet
                    // unless the installation allows private ones.
                    $fail($problem);
                }
            }],
            'format' => ['required', Rule::in(array_keys(WebhookEndpoint::FORMATS))],
            'telegram_token' => ['exclude_unless:format,telegram', 'required', 'string', 'max:200', 'regex:/^[0-9]+:[A-Za-z0-9_-]{20,}$/'],
            'telegram_chat_id' => ['exclude_unless:format,telegram', 'required', 'string', 'max:100', 'regex:/^(?:-?[1-9][0-9]*|@[A-Za-z][A-Za-z0-9_]{4,})$/'],
            'signal_number' => ['exclude_unless:format,signal', 'required', 'regex:/^\+[1-9][0-9]{6,14}$/'],
            'signal_recipient' => ['exclude_unless:format,signal', 'required', 'regex:/^(\+[1-9][0-9]{6,14}|group\.[A-Za-z0-9+\/_=-]{1,200})$/'],
            'signal_token' => ['exclude_unless:format,signal', 'required', 'string', 'min:16', 'max:512', 'regex:/^[A-Za-z0-9._~+\/-]+={0,2}$/'],
            // Pushover: 30 letters and digits each, as its API documents them.
            'pushover_token' => ['exclude_unless:format,pushover', 'required', 'string', 'regex:/\\A[A-Za-z0-9]{30}\\z/'],
            'pushover_user' => ['exclude_unless:format,pushover', 'required', 'string', 'regex:/\\A[A-Za-z0-9]{30}\\z/'],
            'pushover_priority' => ['exclude_unless:format,pushover', 'required', Rule::in(array_keys(WebhookEndpoint::PUSHOVER_PRIORITIES))],
            'pushover_repeat' => ['exclude_unless:format,pushover', 'required', Rule::in(array_keys(WebhookEndpoint::PUSHOVER_REPEATS))],
            // ntfy: the topic characters and length its server accepts. The token ends
            // up in a header, so nothing but token characters gets in, and \z instead
            // of $ because a dollar also matches before a final line break.
            'ntfy_topic' => ['exclude_unless:format,ntfy', 'required', 'string', 'regex:/\\A[-_A-Za-z0-9]{1,64}\\z/'],
            'ntfy_token' => ['exclude_unless:format,ntfy', 'nullable', 'string', 'max:200', 'regex:/\\A[A-Za-z0-9_.~+\/=-]+\\z/'],
            'ntfy_priority' => ['exclude_unless:format,ntfy', 'required', Rule::in(array_keys(WebhookEndpoint::NTFY_PRIORITIES))],
            // The form marks that it offered a choice; a client that never knew
            // about events keeps the old meaning of "everything".
            'events' => ['exclude_unless:events_set,1', 'required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(array_keys(WebhookEndpoint::EVENTS))],
        ], ['events.required' => 'Choose at least one moment to send.']);

        if ($data['format'] === 'telegram') {
            $data['url'] = 'https://api.telegram.org/bot'.$data['telegram_token'].'/sendMessage';
        }
        if ($data['format'] === 'pushover') {
            $data['url'] = 'https://api.pushover.net/1/messages.json';
        }
        $parts = parse_url($data['url']);
        $errors = [];
        // ntfy takes a JSON message at the server's own address; the topic goes in the message.
        if ($data['format'] === 'ntfy') {
            if (! in_array($parts['path'] ?? '', ['', '/'], true) || isset($parts['query']) || isset($parts['fragment'])) {
                $errors['url'] = 'Use the address of the ntfy server itself, without a topic or a path.';
            }
            $data['url'] = rtrim($data['url'], '/').'/';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $errors['url'] = 'Put credentials in the dedicated field, not in the address.';
        }
        if ($data['format'] === 'discord' && (($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== 'discord.com' || ! preg_match('~^/api/webhooks/[0-9]+/[A-Za-z0-9_-]+$~', $parts['path'] ?? ''))) {
            $errors['url'] = 'Use an HTTPS Discord webhook address from discord.com.';
        }
        if ($data['format'] === 'signal' && (($parts['scheme'] ?? '') !== 'https' || ! str_ends_with($parts['path'] ?? '', '/v2/send'))) {
            $errors['url'] = 'Use your authenticated HTTPS Signal bridge endpoint ending in /v2/send.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $options = $data['format'] === 'signal'
            ? ['number' => $data['signal_number'], 'recipient' => $data['signal_recipient'], 'token' => $data['signal_token']] : null;
        if ($data['format'] === 'telegram') {
            $options = ['chat_id' => $data['telegram_chat_id']];
        }
        if ($data['format'] === 'pushover') {
            $options = ['token' => $data['pushover_token'], 'user' => $data['pushover_user'], 'priority' => $data['pushover_priority'], 'repeat' => $data['pushover_repeat']];
        }
        if ($data['format'] === 'ntfy') {
            $options = ['topic' => $data['ntfy_topic'], 'token' => (string) ($data['ntfy_token'] ?? ''), 'priority' => $data['ntfy_priority']];
        }
        $endpoint = WebhookEndpoint::create([
            'label' => $data['label'], 'url' => $data['url'], 'format' => $data['format'], 'enabled' => true, 'options' => $options,
            'allow_private' => (bool) $request->user()?->isAdmin(),
            'events' => isset($data['events']) ? array_values(array_unique($data['events'])) : null,
        ]);

        // The signature only means anything to a generic receiver, but the secret
        // has to exist before the first one fires.
        app(WebhookSecret::class)->ensure();

        if ($request->boolean('send_test')) {
            return $this->sendTest($endpoint, app(OutgoingWebhook::class), __('Destination ":label" saved.', ['label' => $endpoint->label]).' ');
        }

        return redirect()->to(PageUrls::route('admin.integrations.out'))
            ->with('status', __('Destination ":label" saved. Send a test to be sure it arrives.', ['label' => $data['label']]));
    }

    public function destroyEndpoint(WebhookEndpoint $endpoint)
    {
        $label = $endpoint->label;
        $endpoint->delete();

        return redirect()->to(PageUrls::route('admin.integrations.out'))
            ->with('status', __('Destination ":label" removed.', ['label' => $label]));
    }

    public function updateEvents(Request $request, WebhookEndpoint $endpoint)
    {
        $data = $request->validate([
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(array_keys(WebhookEndpoint::EVENTS))],
        ], ['events.required' => 'Choose at least one moment to send.']);
        $endpoint->update(['events' => array_values(array_unique($data['events']))]);

        return redirect()->to(PageUrls::route('admin.integrations.out'))
            ->with('status', __('":label" now receives: :events.', ['label' => $endpoint->label, 'events' => collect($endpoint->events)->map(fn ($e) => __(WebhookEndpoint::EVENTS[$e]))->join(', ')]));
    }

    public function testEndpoint(WebhookEndpoint $endpoint, OutgoingWebhook $webhook)
    {
        return $this->sendTest($endpoint, $webhook);
    }

    protected function sendTest(WebhookEndpoint $endpoint, OutgoingWebhook $webhook, string $prefix = '')
    {
        $ok = $webhook->test($endpoint);
        $endpoint->refresh();

        return redirect()->to(PageUrls::route('admin.integrations.out'))->with(
            'status',
            $prefix.($ok
                ? __('Test sent to ":label" and accepted (HTTP :code). Check the channel.', ['label' => $endpoint->label, 'code' => $endpoint->last_status])
                : __('Test to ":label" failed: :reason.', ['label' => $endpoint->label, 'reason' => rtrim($endpoint->last_error ?: __('no response'), '.')])),
        );
    }

    public function rotateSecret(WebhookSecret $secrets)
    {
        $secrets->rotate();

        return redirect()->to(PageUrls::route('admin.integrations.out'))
            ->with('status', 'Signing secret rotated. Update the receiving end.');
    }
}
