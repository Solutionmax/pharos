<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Http\Controllers\Controller;
use App\Models\Check;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\ProbeLocation;
use App\Models\User;
use App\Services\AutoIncidents;
use App\Services\CheckHistory;
use App\Services\CheckRequest;
use App\Services\CheckTrial;
use App\Services\LatencyHistory;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\PrivateTargets;
use App\Services\Probe;
use App\Services\ServerAgents;
use App\Services\ServerChart;
use App\Services\Uptime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as FormValidator;

class ComponentController extends Controller
{
    /** The fields that decide what a check does, for a run that saves nothing. */
    private const CHECK_FIELDS = [
        'check_type', 'check_target', 'expected_keyword', 'dns_type', 'dns_expected',
        'request_method', 'request_content_type', 'request_body', 'accepted_codes', 'header_names', 'header_names.*', 'header_values', 'header_values.*',
    ];

    public function __construct(protected Uptime $uptime) {}

    public function index()
    {
        $components = Component::with('group', 'check', 'reportedBy', 'serverAgent', 'container.agent.component')->orderBy('position')->orderBy('id')->get();
        $groups = ComponentGroup::orderBy('position')->orderBy('id')->get();
        $enabled = $components->where('enabled', true);

        return view('admin.components', [
            'components' => $components,
            // Services in their page order, then the components that belong to none.
            'sections' => collect([...$groups->all(), null])
                ->map(fn (?ComponentGroup $group) => ['group' => $group, 'components' => $components->where('component_group_id', $group?->id)->values()])
                ->filter(fn ($section) => $section['components']->isNotEmpty())->values(),
            'uptime' => $components->mapWithKeys(fn ($c) => [$c->id => $this->uptime->percentage($c)]),
            // Last 30 days only: at 132px a 90-day strip gives each day 1.4px,
            // which is decoration rather than information.
            'strips' => $components->mapWithKeys(
                fn ($c) => [$c->id => array_slice($this->uptime->bar($c), -30)],
            ),
            'summary' => [
                'total' => $components->count(),
                'down' => $enabled->filter(fn ($c) => $c->status->isDown())->count(),
                'degraded' => $enabled->where('status', ComponentStatus::PerformanceIssues)->count(),
                'checked' => $components->filter(fn ($c) => $c->isChecked())->count(),
                'outside' => $components->filter(fn ($c) => $c->isSetFromOutside())->count(),
                'byHand' => $components->filter(fn ($c) => $c->isSetByHand())->count(),
                'uptime' => Uptime::average($enabled->map(fn ($c) => $this->uptime->percentage($c))),
            ],
        ]);
    }

    public function create()
    {
        return view('admin.component-form', [
            'component' => new Component,
            'groups' => ComponentGroup::orderBy('position')->orderBy('id')->get(),
            'knownTags' => $this->knownTags(),
        ]);
    }

    public function edit(Request $request, Component $component)
    {
        $component->load('check', 'serverAgent.containers.component.group', 'container.agent.component');

        return view('admin.component-form', [
            'component' => $component,
            'groups' => ComponentGroup::orderBy('position')->orderBy('id')->get(),
            'knownTags' => $this->knownTags(),
            // Only a component with a check has runs to show; a manual one gets no panel.
            'recent' => $component->check ? CheckHistory::strip($component) : null,
            // ?range= of the response time chart: one of the known ranges, anything else is a day.
            'latencyRange' => LatencyHistory::range($request->query('range')),
            // A server gets its own chart instead: ?measure= picks CPU, RAM, disk or temperature.
            'serverChart' => $component->serverAgent ? app(ServerChart::class)->build($component->serverAgent, $request->query('measure'), $request->query('range')) : null,
        ]);
    }

    /**
     * Every tag already in use, so the form can offer them instead of asking
     * people to remember how they spelled it last time.
     *
     * @return list<string>
     */
    protected function knownTags(): array
    {
        return Component::whereNotNull('tags')->pluck('tags')
            ->flatMap(fn ($raw) => array_map('trim', explode(',', (string) $raw)))
            ->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * Tags have no table. A tag exists only as text inside some component's
     * comma-separated column, so removing one everywhere means rewriting that
     * column on each component that carries it.
     */
    public function destroyTag(string $tag)
    {
        $wanted = mb_strtolower(trim($tag));
        $touched = 0;

        foreach (Component::whereNotNull('tags')->get() as $component) {
            $kept = array_values(array_filter(
                array_map('trim', explode(',', (string) $component->tags)),
                fn ($t) => $t !== '' && mb_strtolower($t) !== $wanted,
            ));

            if (count($kept) === count($component->tagList())) {
                continue;
            }

            $component->update(['tags' => $kept === [] ? null : implode(', ', $kept)]);
            $touched++;
        }

        return response()->json(['removed' => $tag, 'components' => $touched]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $component = DB::transaction(function () use ($data, $request) {
            $component = Component::create($this->componentAttributes($data));
            $this->syncCheck($component, $data, $request->user());

            return $component;
        });

        // A server is only useful once the line runs on it, and the line is on its edit screen.
        if ($component->source === 'agent') {
            return redirect()->to(PageUrls::route('admin.components.edit', $component))
                ->with('status', __('Component :name added. Now run the line below on the server.', ['name' => $component->name]));
        }

        return redirect()->to(PageUrls::route('admin.components'))
            ->with('status', __('Component :name added.', ['name' => $component->name]));
    }

    public function update(Request $request, Component $component)
    {
        $data = $this->validated($request, $component);

        DB::transaction(function () use ($component, $data, $request) {
            $component->update($this->componentAttributes($data));
            $this->syncCheck($component, $data, $request->user());
            // Without a limit nothing judges the speed any more, so nothing would ever close it.
            if ($component->check()->value('slow_ms') === null) {
                AutoIncidents::close($component, ['slow:'], 'Closed because the slow limit was removed. This incident could not resolve itself any more.');
            }
            if ($component->source !== 'agent') {
                AutoIncidents::close($component, ['limit:'], 'Closed because the server agent was removed. This incident could not resolve itself any more.');
            }
        });

        // Switched to the agent just now: the line with the new key is shown once, on the edit screen.
        if (ServerAgents::revealedKey($component) !== null) {
            return redirect()->to(PageUrls::route('admin.components.edit', $component))
                ->with('status', __('Component :name saved. Now run the line below on the server.', ['name' => $component->name]));
        }

        return redirect()->to(PageUrls::route('admin.components'))
            ->with('status', __('Component :name saved.', ['name' => $component->name]));
    }

    /** The status picked in the list: the one change people make most, without the whole form. */
    public function updateStatus(Request $request, Component $component)
    {
        $data = $request->validate(['status' => ['required', 'integer', 'min:1', 'max:5']]);
        $component->update(['status' => ComponentStatus::from((int) $data['status'])]);

        return redirect()->back(fallback: PageUrls::route('admin.components'))
            ->with('status', __(':name is now set to :status.', ['name' => $component->name, 'status' => __($component->status->label())])
                .($component->check?->enabled ? ' '.__('Its check can set it again on the next run.') : ''));
    }

    public function destroy(Component $component)
    {
        $name = $component->name;
        DB::transaction(function () use ($component) {
            app(ServerAgents::class)->forget($component);
            AutoIncidents::close($component);
            $component->delete();
        });

        return redirect()->to(PageUrls::route('admin.components'))
            ->with('status', __('Component :name deleted, along with its history.', ['name' => $name]));
    }

    /** Runs the check in the form once and says what came back. Nothing is saved, nothing changes. */
    public function tryCheck(Request $request): JsonResponse
    {
        // For the saved header values and what an administrator approved; looked up on this page only.
        $saved = $request->filled('component') ? Component::with('check')->findOrFail($request->integer('component'))->check : null;
        $data = $this->validated($request, $saved?->component, trying: true);
        $check = new Check($this->checkAttributes($data, $saved, $request->user()) + ['timeout_seconds' => ($saved ?? new Check)->timeout_seconds]);

        return response()->json(CheckTrial::describe($check, app(Probe::class)->run($check)));
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Component $component = null, bool $trying = false): array
    {
        $rules = $this->rules($request, $component, $trying);

        return Validator::make(
            $request->all(),
            $trying ? ['source' => ['required', Rule::in(['check'])]] + Arr::only($rules, self::CHECK_FIELDS) : $rules,
            [
                'check_target.required' => __('A built in check needs something to contact.'),
                'check_target.url' => __('An HTTP check needs a full URL, starting with http:// or https://.'),
                'check_target.regex' => __('A TCP check needs host:port, for example mail.example.net:993.'),
                'expected_keyword.prohibited' => __('A HEAD request gets no page back, so there is no text to look for. Pick another method or leave Expected HTTP text empty.'),
            ],
            // The names on the form, not "slow ms" or "dns expected".
            array_map('__', [
                'check_interval' => 'Interval (seconds)', 'slow_ms' => 'Slow above (ms)', 'slow_runs' => 'Slow checks in a row',
                'dns_expected' => 'Expected DNS value', 'dns_type' => 'DNS record type', 'expected_keyword' => 'Expected HTTP text',
                'check_target' => 'Target', 'slow_status' => 'Then show', 'component_group_id' => 'Group', 'link' => 'Link',
                'request_method' => 'Method', 'request_content_type' => 'Content type', 'request_body' => 'Body', 'accepted_codes' => 'Counts as up',
                'header_names' => 'Headers', 'header_values' => 'Headers', 'header_names.*' => 'Header name', 'header_values.*' => 'Header value',
            ]),
        )->after(fn (FormValidator $validator) => $this->checkRequestOptions($validator, $request, $component?->check, $trying))->validate();
    }

    /** What the rules per field cannot see: the headers as pairs, and what the request as a whole may do. */
    protected function checkRequestOptions(FormValidator $validator, Request $request, ?Check $saved, bool $trying): void
    {
        $errors = $validator->errors();
        if ($request->input('source') !== 'check' || $request->input('check_type', 'http') !== 'http'
            || $errors->hasAny(['check_type', 'check_target', 'header_names', 'header_names.*', 'header_values', 'header_values.*'])) {
            return;
        }
        $target = (string) $request->input('check_target');
        foreach (CheckRequest::headerProblems($request->all(), $saved, $target) as $field => $problem) {
            $errors->add($field, $problem);
        }
        if ($errors->hasAny(['header_names', 'header_names.*', 'header_values.*', 'request_method', 'request_body', 'request_content_type', 'accepted_codes'])) {
            return;
        }
        $check = new Check(['type' => CheckType::Http, 'target' => $target] + CheckRequest::columns($request->all(), $saved, $target, $request->user()?->id));
        $private = $saved?->allow_private && $saved->target === $target && ! PrivateTargets::mayChoose($request->user())
            ? PrivateTargets::problem((string) PrivateTargets::host('http', $target)) : null;

        // A yes or no about any text, on a page this person cannot open: enough of them read that page.
        $text = (string) $request->input('expected_keyword');
        $borrowed = ! $request->user()?->isAdmin()
            && collect($check->request_headers)->contains(fn (array $header) => $header['by'] !== $request->user()?->id);
        if ($text !== '' && $text !== (string) $saved?->expected_keyword && ($private !== null || $borrowed)) {
            $errors->add('expected_keyword', __('This check opens a page you may not open yourself, so only an installation administrator can change the text it looks for.'));
        }
        // A value someone else typed goes out with the request it was typed for, not with one this person makes up.
        if ($borrowed && $saved !== null && ($saved->target !== $target || ! CheckRequest::sendsTheSame($saved, $check))) {
            $errors->add('header_names', __('This check sends a header value someone else typed. Type that value yourself to change the address, the method, the headers or the body, or ask an installation administrator.'));
        }
        if ($trying) {
            return;
        }
        // What nobody can read any more would silently be gone after saving something else.
        $lost = $saved !== null && collect(['request_headers', 'request_body'])->contains(fn (string $key) => ($saved->getAttributes()[$key] ?? null) !== null
            && $saved->getAttribute($key) === null && $check->getAttribute($key) === null);
        if ($lost && ! $request->boolean('forget_request')) {
            $errors->add('header_names', __('The saved headers and body cannot be read any more. Type them again, or tick that they can be removed.'));
        }
        // What an administrator approved on a private address is that request, not any request there.
        if ($private !== null && ! CheckRequest::sendsTheSame($saved, $check)) {
            $errors->add('check_target', $private);
        }
        // Whoever holds the key of a location reads what it is sent, so it would never get these values.
        $refused = $saved?->locations()->where('enabled', true)->get()->first(fn (ProbeLocation $location) => ! $location->mayHaveValuesOf($check));
        if ($refused !== null) {
            $errors->add('header_names', __('The probe location :name belongs to someone else, so it may not have this header value. Remove that location first, or have an installation administrator add it.', ['name' => $refused->name]));
        }
    }

    /**
     * The target's shape depends on the kind of check. Without this the form
     * happily saves "192.168.1.8:5000" as an HTTP check — which can never
     * succeed, and reports it as an outage of a service that is running.
     */
    protected function rules(Request $request, ?Component $component = null, bool $trying = false): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            // Schemes pinned: this is rendered as an href on the public page, and
            // a bare "url" rule lets a javascript: URL through on some inputs.
            'link' => ['nullable', 'url:http,https', 'max:255'],
            'tags' => ['nullable', 'string', 'max:255'],
            'component_group_id' => ['nullable', Rule::exists('component_groups', 'id')->where('status_page_id', app(PageContext::class)->id())],
            'status' => ['required', 'integer', 'min:1', 'max:5'],
            'enabled' => ['sometimes', 'boolean'],
            'show_uptime' => ['sometimes', 'boolean'],
            // A container component only comes from the picker on its server, and stays one.
            'source' => ['required', $component?->container ? Rule::in(['docker']) : Rule::in(['manual', 'check', 'kuma', 'webhook', 'heartbeat', 'upstream', 'agent'])],
            'check_type' => ['nullable', Rule::in(array_diff(array_column(CheckType::cases(), 'value'), $request->input('source') === 'check' ? CheckType::pushedValues() : []))],
            'check_target' => ['nullable', 'string', 'max:255'],
            'check_interval' => ['nullable', 'integer', 'min:30', 'max:86400'],
            'expected_keyword' => ['nullable', 'string', 'max:1000'],
            'dns_type' => ['nullable', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT'])],
            'dns_expected' => ['nullable', 'string', 'max:1000'],
            'show_latency' => ['sometimes', 'boolean'],
            // Below the timeout, or a slow answer could only ever arrive as a failed one.
            'slow_ms' => ['nullable', 'integer', 'min:1', 'max:'.$this->slowLimitMax($component?->check)],
            'slow_runs' => ['nullable', 'integer', 'min:1', 'max:20'],
            'slow_status' => ['nullable', Rule::in([ComponentStatus::PerformanceIssues->value, ComponentStatus::PartialOutage->value])],
        ];

        if ($request->input('source') === 'agent') {
            return $rules + ServerAgents::rules();
        }

        if ($request->input('source') === 'check') {
            if ($request->input('check_type') === 'dns') {
                $rules['dns_type'] = ['required', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT'])];
                $rules['dns_expected'] = ['required', 'string', 'max:1000'];
                $rules['check_target'] = ['required', 'string', 'max:253', 'regex:/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.?$/i'];

                return $rules;
            }
            $rules['check_target'] = match ($request->input('check_type')) {
                'tcp' => ['bail', 'required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+:\d{1,5}$/'],
                'ping' => ['bail', 'required', 'string', 'max:253', fn (string $attribute, mixed $value, \Closure $fail) => PrivateTargets::host('ping', (string) $value) === null
                    ? $fail(__('A ping check needs a host name or an IP address, without a port.')) : null],
                default => ['bail', 'required', 'url:http,https', 'max:255'],
            };
            // Trying asks the same rules at the moment it runs, and names no address when they say no.
            if (! $trying) {
                $rules['check_target'][] = $this->privateTargetRule($request, $component);
            }
            if ($request->input('check_type', 'http') === 'http') {
                return $this->requestRules($request) + $rules;
            }
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    protected function requestRules(Request $request): array
    {
        return [
            'request_method' => ['nullable', Rule::in(CheckRequest::METHODS)],
            'request_content_type' => ['nullable', Rule::in(CheckRequest::CONTENT_TYPES)],
            'request_body' => ['nullable', 'string', fn (string $attribute, mixed $value, \Closure $fail) => CheckRequest::validBody((string) $value)
                ? null : $fail(__('The body has to be text of at most :max bytes.', ['max' => CheckRequest::MAX_BODY_BYTES]))],
            'accepted_codes' => ['nullable', 'string', 'max:255', fn (string $attribute, mixed $value, \Closure $fail) => CheckRequest::validCodes((string) $value)
                ? null : $fail(__('Use status codes from 100 to 599, or a whole range such as 2xx. Put a comma between them.'))],
            'header_names' => ['nullable', 'array'],
            'header_names.*' => ['nullable', 'string'],
            'header_values' => ['nullable', 'array'],
            'header_values.*' => ['nullable', 'string'],
            // HEAD answers without a page, so there is no text to find.
            'expected_keyword' => ['nullable', 'string', 'max:1000', Rule::prohibitedIf($request->input('request_method') === 'HEAD')],
        ];
    }

    /** The highest slow limit in milliseconds that the check's timeout still lets through. */
    public static function slowLimitMax(?Check $check): int
    {
        return ($check ?? new Check)->timeout_seconds * 1000 - 1;
    }

    /**
     * A page editor may not aim a check at a private network unless the
     * installation allows it. A target an installation administrator saved
     * may stay while an editor changes the rest of the component.
     */
    protected function privateTargetRule(Request $request, ?Component $component): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($request, $component) {
            $type = in_array($request->input('check_type'), ['ping', 'tcp'], true) ? $request->input('check_type') : 'http';
            $host = PrivateTargets::host($type, (string) $value);
            if ($type === 'tcp' && ! PrivateTargets::validPort((string) $value)) {
                $fail(__('The port must be a number from 1 to 65535.'));

                return;
            }
            // This machine and link local fail on every run, for everyone: say so now
            // instead of saving a check that opens a public incident.
            if ($host !== null && ($problem = PrivateTargets::never($host)) !== null) {
                $fail($problem);

                return;
            }
            if (PrivateTargets::mayChoose($request->user()) || $this->keepsCheckTarget($component?->check, $type, (string) $value)) {
                return;
            }
            if ($host !== null && ($problem = PrivateTargets::problem($host)) !== null) {
                $fail($problem);
            }
        };
    }

    protected function keepsCheckTarget(?Check $check, string $type, string $target): bool
    {
        return $check !== null && $check->type->value === $type && $check->target === $target;
    }

    protected function componentAttributes(array $data): array
    {
        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'link' => $data['link'] ?? null,
            'tags' => $data['tags'] ?? null,
            'component_group_id' => $data['component_group_id'] ?? null,
            'status' => ComponentStatus::from((int) $data['status']),
            'enabled' => (bool) ($data['enabled'] ?? false),
            'show_uptime' => (bool) ($data['show_uptime'] ?? false),
            'show_latency' => (bool) ($data['show_latency'] ?? false),
            'source' => $data['source'],
        ];
    }

    /** A component whose source is not a check must not keep a stale one around. */
    protected function syncCheck(Component $component, array $data, ?User $savedBy = null): void
    {
        // The picker on the server owns a container's check; the form leaves it alone.
        if ($data['source'] === 'docker') {
            return;
        }
        if ($data['source'] === 'agent') {
            app(ServerAgents::class)->sync($component, $data);

            return;
        }
        // Leaving the agent: the key stops working and the containers leave with it.
        app(ServerAgents::class)->forget($component);

        $wantsCheck = in_array($data['source'], ['check', 'heartbeat'], true);

        if (! $wantsCheck) {
            $component->check?->delete();

            return;
        }

        $check = $this->checkAttributes($data, $component->check, $savedBy);

        if ($check['target'] === '') {
            $component->check?->delete();

            return;
        }

        // Another kind of check starts afresh: a heartbeat would otherwise count its
        // silence from the last run of the HTTP check it replaced.
        $fresh = $component->check !== null && $component->check->type !== $check['type']
            ? ['last_run_at' => null, 'consecutive_failures' => 0, 'consecutive_successes' => 0]
            : [];

        Check::updateOrCreate(['component_id' => $component->id], $fresh + $check + ['enabled' => true]);
    }

    /**
     * The check in the form, to save it or to try it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function checkAttributes(array $data, ?Check $saved, ?User $savedBy): array
    {
        $isHeartbeat = $data['source'] === 'heartbeat';
        $type = $isHeartbeat ? CheckType::Heartbeat : CheckType::from($data['check_type'] ?? 'http');
        $target = $isHeartbeat ? ($saved?->target ?: 'hb_'.Str::random(24)) : ($data['check_target'] ?? '');
        $isDns = $type === CheckType::Dns;

        $check = [
            'type' => $type,
            'target' => $target,
            'interval_seconds' => $data['check_interval'] ?? 60,
            'expected_keyword' => $type === CheckType::Http ? ($data['expected_keyword'] ?? null) : null,
            'dns_type' => $isDns ? ($data['dns_type'] ?? null) : null,
            'dns_expected' => $isDns ? ($data['dns_expected'] ?? null) : null,
            // A DNS lookup and a heartbeat have no response time worth a limit.
            'slow_ms' => in_array($type, [CheckType::Http, CheckType::Ping, CheckType::Tcp], true) ? ($data['slow_ms'] ?? null) : null,
            'slow_runs' => $data['slow_runs'] ?? 3,
            'slow_status' => (int) ($data['slow_status'] ?? ComponentStatus::PerformanceIssues->value),
        ] + ($type === CheckType::Http ? CheckRequest::columns($data, $saved, $target, $savedBy?->id) : CheckRequest::none());

        // Set by an installation administrator, private networks are fine at run time too.
        // An editor keeps that only while the check goes to the same target with the same request.
        return $check + ['allow_private' => $savedBy?->isAdmin()
            || ($saved?->allow_private && $this->keepsCheckTarget($saved, $type->value, $target) && CheckRequest::sendsTheSame($saved, new Check($check)))];
    }
}
