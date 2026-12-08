<?php

namespace App\Http\Controllers\Api;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentTemplate;
use App\Models\IncidentUpdate;
use App\Rules\StartedAlready;
use App\Services\ComponentRecovery;
use App\Services\OutgoingWebhook;
use App\Services\PageContext;
use App\Services\PublicComponents;
use App\Services\TokenAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IncidentController extends Controller
{
    public function __construct(protected OutgoingWebhook $webhook) {}

    public function index(Request $request)
    {
        // A valid token also sees internal incidents: an integration that opened
        // one for a hidden service has to be able to find it again to resolve it.
        $plain = $request->bearerToken() ?: $request->header('X-Cachet-Token');
        $token = $plain ? ApiToken::findByPlaintext($plain) : null;
        $trusted = $token && TokenAccess::allows($token, app(PageContext::class)->id());

        $incidents = Incident::query()->when(! $trusted, fn ($q) => $q->public())
            ->with(['updates', 'components' => fn ($q) => $q->when(! $trusted, fn ($q) => $q->whereIn('components.id', PublicComponents::query()->select('id')))])
            ->latest('occurred_at')->limit(50)->get();

        return response()->json([
            'meta' => ['pagination' => [
                'total' => $incidents->count(),
                'count' => $incidents->count(),
                'per_page' => $incidents->count(),
                'current_page' => 1,
                'total_pages' => 1,
            ]],
            'data' => $incidents->map(fn ($i) => $this->present($i))->all(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required_without:template', 'string', 'max:255'],
            'template' => ['sometimes', 'string', Rule::exists('incident_templates', 'slug')->where('status_page_id', app(PageContext::class)->id())],
            'vars' => ['sometimes', 'array', 'max:50'],
            'vars.*' => ['string', 'max:255'],
            'status' => ['required'],
            'message' => ['required_without:template', 'string', 'max:20000'],
            'component_id' => ['sometimes', 'integer'],
            'component_status' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'impact' => ['sometimes', Rule::in(['minor', 'major', 'critical'])],
            'visibility' => ['sometimes', Rule::in(['public', 'authenticated', 'internal'])],
            'components' => ['sometimes', 'array', 'max:500'],
            'auto_resolve' => ['sometimes', 'boolean'],
            'notify' => ['sometimes', 'boolean'],
            'occurred_at' => ['sometimes', 'date', new StartedAlready],
        ]);

        $status = $this->parseStatus($data['status']);

        if (! $status) {
            return response()->json([
                'error' => 'Unknown status. Use investigating, identified, watching or resolved, or 1-4.',
            ], 422);
        }

        $name = $data['name'] ?? null;
        $message = $data['message'] ?? null;

        if (isset($data['template'])) {
            $template = IncidentTemplate::where('slug', $data['template'])->firstOrFail();
            $vars = $data['vars'] ?? [];
            $filled = [];
            if ($name === null) {
                $name = $filled[] = $template->render('title_template', $vars);
            }
            if ($message === null) {
                $message = $filled[] = $template->render('body_template', $vars);
            }
            // A variable left out would go public and to every subscriber as "{{ who }}".
            $missing = IncidentTemplate::placeholders(implode("\n", $filled));
            if ($missing !== []) {
                throw ValidationException::withMessages(['vars' => __('The template still needs values in vars for: :names.', ['names' => implode(', ', $missing)])]);
            }
        }

        $components = $this->componentMap($data);
        // A monitoring system (Zabbix, a script) that does not say otherwise
        // must not announce the outage of a hidden service to the world.
        $visibility = $data['visibility'] ?? PublicComponents::automaticVisibility(
            collect(array_keys($components))->map(fn ($id) => $this->findComponent($id)?->id)->filter()->values()->all(),
        );

        $incident = DB::transaction(function () use ($data, $components, $visibility, $name, $message, $status, $request) {
            $incident = Incident::create([
                'name' => $name,
                'status' => $status,
                'impact' => $data['impact'] ?? 'minor',
                'visibility' => $visibility,
                'auto_resolve' => $data['auto_resolve'] ?? false,
                'source' => 'api',
                'occurred_at' => $data['occurred_at'] ?? now(),
                'resolved_at' => $status === IncidentStatus::Resolved ? now() : null,
            ]);

            $this->applyComponents($incident, $components, $request->attributes->get('api_token'));

            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => $status,
                'message' => $message,
                'automatic' => false,
            ]);

            return $incident;
        });

        $incident = $incident->fresh(['updates', 'components']);
        $this->webhook->incidentChanged($incident, 'incident.created');

        return response()->json(['data' => $this->present($incident)], 201);
    }

    /** Adds an update to an existing incident, which is how a timeline is built. */
    public function addUpdate(Request $request, Incident $incident)
    {
        $data = $request->validate([
            'status' => ['required'],
            'message' => ['required', 'string', 'max:20000'],
            'components' => ['sometimes', 'array', 'max:500'],
        ]);

        $status = $this->parseStatus($data['status']);

        if (! $status) {
            return response()->json(['error' => 'Unknown status.'], 422);
        }

        DB::transaction(function () use ($incident, $status, $data, $request) {
            $this->applyComponents($incident, $data['components'] ?? [], $request->attributes->get('api_token'));

            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => $status,
                'message' => $data['message'],
                'automatic' => false,
            ]);

            $incident->update([
                'status' => $status,
                'resolved_at' => $status === IncidentStatus::Resolved ? now() : $incident->resolved_at,
            ]);

            // Same rule as the admin: closing an incident puts its components
            // back, as far as the incidents still open allow, unless this request
            // set them itself (by id or by name).
            if ($status === IncidentStatus::Resolved) {
                $token = $request->attributes->get('api_token');
                $named = array_values(array_filter(array_map(
                    fn ($key) => $this->findComponent($key)?->id,
                    array_keys($data['components'] ?? []),
                )));
                ComponentRecovery::restore($incident, $named, fn (Component $component) => $component->reportedAttributes($token, 'webhook'));
            }
        });

        $incident = $incident->fresh(['updates', 'components']);
        $this->webhook->incidentChanged($incident, 'incident.updated');

        return response()->json(['data' => $this->present($incident)]);
    }

    /**
     * Accepts {"4": "partial_outage"} or {"4": 3}. Cachet 2.x allows a single
     * component per incident; a hypervisor failure takes down more than one.
     */
    /**
     * Cachet 2.x sends the status as 1-4, newer clients send the name. Both are
     * the same four states, so accept either rather than break existing scripts.
     */
    protected function parseStatus(mixed $status): ?IncidentStatus
    {
        if (is_int($status) || (is_string($status) && preg_match('/^[1-4]$/D', $status))) {
            return IncidentStatus::tryFrom((int) $status);
        }
        if (! is_string($status) || strlen($status) > 40) {
            return null;
        }

        try {
            return IncidentStatus::fromName((string) $status);
        } catch (\ValueError) {
            return null;
        }
    }

    /**
     * Cachet 2.x attaches exactly one component through component_id +
     * component_status; ours takes a map. Fold the flat pair into the map.
     *
     * @param  array<string, mixed>  $data
     * @return array<int|string, mixed>
     */
    protected function componentMap(array $data): array
    {
        $components = $data['components'] ?? [];

        if (isset($data['component_id'])) {
            $components[$data['component_id']] = $data['component_status'] ?? ComponentStatus::MajorOutage->value;
        }

        return $components;
    }

    protected function applyComponents(Incident $incident, array $components, ?ApiToken $token): void
    {
        foreach ($components as $id => $status) {
            $component = $this->findComponent($id);

            if (! $component) {
                throw ValidationException::withMessages(['components' => __('Choose components from this page.')]);
            }
            if (! is_int($status) && ! is_string($status)) {
                throw ValidationException::withMessages(['components' => __('Use a valid component status.')]);
            }
            $value = is_int($status) || preg_match('/^[1-5]$/D', (string) $status)
                ? ComponentStatus::tryFrom((int) $status)
                : $this->statusFromSlug((string) $status);
            if (! $value) {
                throw ValidationException::withMessages(['components' => __('Use a valid component status.')]);
            }

            $incident->components()->syncWithoutDetaching([
                $component->id => ['status' => $value->value],
            ]);

            $component->update(['status' => $value, ...$component->reportedAttributes($token, 'webhook')]);
        }
    }

    /** A component of this page by id, or by name as older scripts send it. */
    protected function findComponent(int|string $id): ?Component
    {
        return Component::find($id) ?? Component::where('name', $id)->first();
    }

    protected function statusFromSlug(string $slug): ?ComponentStatus
    {
        return match (strtolower($slug)) {
            'operational' => ComponentStatus::Operational,
            'degraded', 'performance', 'performance_issues' => ComponentStatus::PerformanceIssues,
            'partial', 'partial_outage' => ComponentStatus::PartialOutage,
            'major', 'major_outage' => ComponentStatus::MajorOutage,
            'maintenance', 'under_maintenance' => ComponentStatus::UnderMaintenance,
            default => null,
        };
    }

    protected function present(Incident $i): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'status' => $i->status->value,
            'status_name' => $i->status->label(),
            'impact' => $i->impact->value,
            'visibility' => $i->visibility,
            'source' => $i->source,
            'occurred_at' => $i->occurred_at?->toIso8601String(),
            'resolved_at' => $i->resolved_at?->toIso8601String(),
            // A draft is the operator's alone: only a published postmortem leaves the admin.
            'postmortem' => $i->postmortemPublished() ? [
                'published_at' => $i->postmortem_published_at->toIso8601String(),
                'what_happened' => $i->postmortem()['happened'] ?? null,
                'root_cause' => $i->postmortem()['cause'] ?? null,
                'what_we_change' => $i->postmortem()['changes'] ?? [],
            ] : null,
            'components' => $i->components->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'status' => (int) $c->pivot?->getAttribute('status'),
            ])->all(),
            'updates' => $i->updates->map(fn ($u) => [
                'status' => $u->status->value,
                'status_name' => $u->status->label(),
                'message' => $u->message,
                'automatic' => $u->automatic,
                'created_at' => $u->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
