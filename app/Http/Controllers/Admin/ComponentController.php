<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Http\Controllers\Controller;
use App\Models\Check;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Services\AutoIncidents;
use App\Services\CheckHistory;
use App\Services\LatencyHistory;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\PrivateTargets;
use App\Services\ServerAgents;
use App\Services\ServerChart;
use App\Services\Uptime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ComponentController extends Controller
{
    public function __construct(protected Uptime $uptime) {}

    public function index()
    {
        $components = Component::with('group', 'check', 'reportedBy', 'serverAgent', 'container.agent.component')->orderBy('position')->get();
        $groups = ComponentGroup::orderBy('position')->get();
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
            'groups' => ComponentGroup::orderBy('position')->get(),
            'knownTags' => $this->knownTags(),
        ]);
    }

    public function edit(Request $request, Component $component)
    {
        $component->load('check', 'serverAgent.containers.component.group', 'container.agent.component');

        return view('admin.component-form', [
            'component' => $component,
            'groups' => ComponentGroup::orderBy('position')->get(),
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
        $savedByAdmin = (bool) $request->user()?->isAdmin();

        $component = DB::transaction(function () use ($data, $savedByAdmin) {
            $component = Component::create($this->componentAttributes($data));
            $this->syncCheck($component, $data, $savedByAdmin);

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
        $savedByAdmin = (bool) $request->user()?->isAdmin();

        DB::transaction(function () use ($component, $data, $savedByAdmin) {
            $component->update($this->componentAttributes($data));
            $this->syncCheck($component, $data, $savedByAdmin);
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

    protected function validated(Request $request, ?Component $component = null): array
    {
        return $request->validate(
            $this->rules($request, $component),
            [
                'check_target.required' => __('A built in check needs something to contact.'),
                'check_target.url' => __('An HTTP check needs a full URL, starting with http:// or https://.'),
                'check_target.regex' => __('A TCP check needs host:port, for example mail.example.net:993.'),
            ],
            // The names on the form, not "slow ms" or "dns expected".
            array_map('__', [
                'check_interval' => 'Interval (seconds)', 'slow_ms' => 'Slow above (ms)', 'slow_runs' => 'Slow checks in a row',
                'dns_expected' => 'Expected DNS value', 'dns_type' => 'DNS record type', 'expected_keyword' => 'Expected HTTP text',
                'check_target' => 'Target', 'slow_status' => 'Then show', 'component_group_id' => 'Group', 'link' => 'Link',
            ]),
        );
    }

    /**
     * The target's shape depends on the kind of check. Without this the form
     * happily saves "192.168.1.8:5000" as an HTTP check — which can never
     * succeed, and reports it as an outage of a service that is running.
     */
    protected function rules(Request $request, ?Component $component = null): array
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
            'check_type' => ['nullable', Rule::in(array_column(CheckType::cases(), 'value'))],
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
            $rules['check_target'] = $request->input('check_type') === 'tcp'
                ? ['bail', 'required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+:\d{1,5}$/']
                : ['bail', 'required', 'url:http,https', 'max:255'];
            $rules['check_target'][] = $this->privateTargetRule($request, $component);
        }

        return $rules;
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
            $type = $request->input('check_type') === 'tcp' ? 'tcp' : 'http';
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
    protected function syncCheck(Component $component, array $data, bool $savedByAdmin = false): void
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

        $isHeartbeat = $data['source'] === 'heartbeat';

        $target = $isHeartbeat
            ? ($component->check?->target ?: 'hb_'.Str::random(24))
            : ($data['check_target'] ?? '');

        if (! $isHeartbeat && $target === '') {
            $component->check?->delete();

            return;
        }

        $type = $isHeartbeat ? CheckType::Heartbeat : CheckType::from($data['check_type'] ?? 'http');
        // Set by an installation administrator, private networks are fine at run
        // time too. An editor keeps that only while the target stays the same.
        $allowPrivate = $savedByAdmin || ($component->check?->allow_private && $this->keepsCheckTarget($component->check, $type->value, $target));
        // Another kind of check starts afresh: a heartbeat would otherwise count its
        // silence from the last run of the HTTP check it replaced.
        $fresh = $component->check !== null && $component->check->type !== $type
            ? ['last_run_at' => null, 'consecutive_failures' => 0, 'consecutive_successes' => 0]
            : [];

        Check::updateOrCreate(
            ['component_id' => $component->id],
            $fresh + [
                'type' => $type,
                'target' => $target,
                'allow_private' => $allowPrivate,
                'interval_seconds' => $data['check_interval'] ?? 60,
                'expected_keyword' => ($data['check_type'] ?? '') === 'http' ? ($data['expected_keyword'] ?? null) : null,
                'dns_type' => ($data['check_type'] ?? '') === 'dns' ? ($data['dns_type'] ?? null) : null,
                'dns_expected' => ($data['check_type'] ?? '') === 'dns' ? ($data['dns_expected'] ?? null) : null,
                // A DNS lookup and a heartbeat have no response time worth a limit.
                'slow_ms' => in_array($type, [CheckType::Http, CheckType::Tcp], true) ? ($data['slow_ms'] ?? null) : null,
                'slow_runs' => $data['slow_runs'] ?? 3,
                'slow_status' => (int) ($data['slow_status'] ?? ComponentStatus::PerformanceIssues->value),
                'enabled' => true,
            ],
        );
    }
}
