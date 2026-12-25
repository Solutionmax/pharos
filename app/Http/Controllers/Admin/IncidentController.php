<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\Incident;
use App\Models\IncidentTemplate;
use App\Models\IncidentUpdate;
use App\Rules\EndedAfterStart;
use App\Rules\NoTemplatePlaceholders;
use App\Rules\StartedAlready;
use App\Services\Audit;
use App\Services\ComponentRecovery;
use App\Services\OutgoingWebhook;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\PostmortemNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IncidentController extends Controller
{
    public function __construct(protected OutgoingWebhook $webhook) {}

    public function index(Request $request)
    {
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $state = $request->query('state');
        $state = in_array($state, ['open', 'resolved'], true) ? $state : null;
        $matching = fn () => Incident::with(['components', 'updates'])
            ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"));

        // Open incidents lead: they are the ones that need a hand today. The
        // filters decide which of the two sections are shown.
        $open = $state === 'resolved' ? collect() : $matching()->whereNull('resolved_at')->latest('occurred_at')->get();
        $incidents = $state === 'open'
            ? $matching()->whereRaw('1 = 0')->paginate(25)
            : $matching()->whereNotNull('resolved_at')->latest('occurred_at')->paginate(25)->withQueryString();

        // Repeat outages on the same target are counted so a weekly failure reads
        // as a pattern instead of four unrelated rows.
        $repeats = Incident::selectRaw('grouping_key, count(*) as total')
            ->whereNotNull('grouping_key')
            ->where('occurred_at', '>=', now()->subDays(30))
            ->groupBy('grouping_key')
            ->having('total', '>', 1)
            ->pluck('total', 'grouping_key');

        $all = Incident::query();
        $resolved = (clone $all)->whereNotNull('resolved_at')
            ->where('occurred_at', '>=', now()->subDays(30))->get();

        $summary = [
            'open' => (clone $all)->whereNull('resolved_at')->count(),
            'total' => (clone $all)->count(),
            'month' => (clone $all)->where('occurred_at', '>=', now()->subDays(30))->count(),
            'automatic' => (clone $all)->where('source', 'check')
                ->where('occurred_at', '>=', now()->subDays(30))->count(),
            // Mean time to resolve, in minutes, over the last 30 days.
            'mttr' => $resolved->isEmpty() ? null : (int) round(
                $resolved->avg(fn ($i) => $i->occurred_at->diffInMinutes($i->resolved_at)),
            ),
        ];

        return view('admin.incidents', compact('open', 'incidents', 'repeats', 'search', 'state', 'summary'));
    }

    public function create()
    {
        return view('admin.incident-form', [
            'templates' => IncidentTemplate::orderBy('name')->get(),
            'components' => Component::with('group')->orderBy('position')->orderBy('id')->get(),
            'canUseTemplates' => request()->user()->canEditPage(app(PageContext::class)->id()),
        ]);
    }

    public function store(Request $request)
    {
        // The form's per-component <select> always posts something, even the
        // "leave unchanged" option (value=""). Drop those before validating —
        // otherwise picking a status for one component while leaving any
        // other on "unchanged" fails the whole request.
        // ConvertEmptyStringsToNull has already turned the "leave unchanged"
        // option's empty string into null by the time this runs.
        $request->merge([
            'components' => array_filter(
                $request->input('components', []),
                fn ($status) => $status !== null && $status !== '',
            ),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', new NoTemplatePlaceholders],
            'message' => ['required', 'string', 'max:20000', new NoTemplatePlaceholders],
            'status' => ['required', 'integer', 'min:1', 'max:4'],
            'impact' => ['required', Rule::in(['minor', 'major', 'critical'])],
            'visibility' => ['required', Rule::in(['public', 'authenticated', 'internal'])],
            'pinned' => ['sometimes', 'boolean'],
            'auto_resolve' => ['sometimes', 'boolean'],
            'occurred_at' => ['nullable', 'date', new StartedAlready],
            // Only a resolved incident has an end: a value left in the hidden field otherwise is ignored.
            'resolved_at' => ['exclude_unless:status,4', 'nullable', 'date', new EndedAfterStart($request->input('occurred_at'))],
            'quiet' => ['exclude_unless:status,4', 'boolean'],
            'components' => ['sometimes', 'array'],
            'components.*' => ['integer', 'min:1', 'max:5'],
        ]);

        $status = IncidentStatus::from((int) $data['status']);
        // Logged after the fact: it ended when it ended, and only then may it stay quiet.
        $resolved = $status === IncidentStatus::Resolved;
        $quiet = $resolved && (bool) ($data['quiet'] ?? false);
        $resolvedAt = $resolved ? ($data['resolved_at'] ?? now()) : null;

        $incident = DB::transaction(function () use ($data, $status, $resolved, $quiet, $resolvedAt) {
            $incident = Incident::create([
                'name' => $data['name'],
                'status' => $status,
                'impact' => $data['impact'],
                'visibility' => $data['visibility'],
                'pinned' => (bool) ($data['pinned'] ?? false),
                'auto_resolve' => (bool) ($data['auto_resolve'] ?? false),
                'source' => 'manual',
                'occurred_at' => $data['occurred_at'] ?? now(),
                'resolved_at' => $resolvedAt,
            ]);

            // The form posts components[<id>] = status; a key that is not a component is dropped rather than tripping the foreign key.
            $known = Component::whereKey(array_keys($data['components'] ?? []))->pluck('id')->all();

            foreach ($data['components'] ?? [] as $componentId => $componentStatus) {
                if (! in_array((int) $componentId, $known, true)) {
                    continue;
                }
                $incident->components()->attach($componentId, ['status' => (int) $componentStatus]);
                // Over already: the history keeps what it hit, the page shows no outage now.
                if (! $resolved) {
                    $value = ComponentStatus::from((int) $componentStatus)->value;
                    // One statement without the model, so it stamps the time of the change itself.
                    Component::whereKey($componentId)->where('status', '!=', $value)
                        ->update(['status' => $value, 'status_changed_at' => now()]);
                }
            }

            $update = fn () => IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => $status,
                'message' => $data['message'],
            ] + ($resolved ? ['created_at' => $incident->resolved_at, 'updated_at' => $incident->resolved_at] : []));
            // Its created hook queues the subscriber mail and webhooks; Log only skips it.
            if ($quiet) {
                // withoutEvents also skips the audit hook, so the audit log gets the entry by hand.
                $created = IncidentUpdate::withoutEvents($update);
                Audit::record($created->auditAction('created'), $created, $created->auditCreated());
            } else {
                $update();
            }

            return $incident;
        });

        if ($quiet) {
            return redirect()->to(PageUrls::route('admin.incidents'))
                ->with('status', __('Incident ":name" logged. Nobody was notified.', ['name' => $incident->name]));
        }

        $this->webhook->incidentChanged($incident->fresh('components'), 'incident.created');

        return redirect()->to(PageUrls::route('admin.incidents'))
            ->with('status', __('Incident ":name" published.', ['name' => $incident->name]));
    }

    public function addUpdate(Request $request, Incident $incident)
    {
        $data = $request->validate([
            'status' => ['required', 'integer', 'min:1', 'max:4'],
            'message' => ['required', 'string', 'max:20000'],
        ]);

        $this->postUpdate($incident, IncidentStatus::from((int) $data['status']), $data['message']);

        return redirect()->to(PageUrls::route('admin.incidents'))->with('status', 'Update posted.');
    }

    /** The one button for the common ending: resolved, with a sensible line if none is given. */
    public function resolve(Request $request, Incident $incident)
    {
        $data = $request->validate(['message' => ['nullable', 'string', 'max:20000']]);
        $message = trim((string) ($data['message'] ?? '')) ?: 'This incident has been resolved. Everything is working normally again.';

        $held = $this->postUpdate($incident, IncidentStatus::Resolved, $message);

        return redirect()->to(PageUrls::route('admin.incidents'))
            ->with('status', $this->resolvedMessage($incident, $held));
    }

    /**
     * Says which components did not go back to Operational, and why, so nobody
     * thinks the button failed.
     *
     * @param  list<Component>  $held
     */
    protected function resolvedMessage(Incident $incident, array $held): string
    {
        $named = fn (array $components) => implode(', ', array_map(
            fn (Component $c) => $c->name.' ('.__($c->status->label()).')',
            $components,
        ));
        [$maintenance, $incidents] = collect($held)->partition(fn (Component $c) => $c->status === ComponentStatus::UnderMaintenance);

        $lines = [__('Incident ":name" resolved.', ['name' => $incident->name])];
        if ($held === []) {
            $lines[] = __('Its components are operational again.');
        }
        if ($incidents->isNotEmpty()) {
            $lines[] = __('Another open incident still affects :components.', ['components' => $named($incidents->all())]);
        }
        if ($maintenance->isNotEmpty()) {
            $lines[] = __('Maintenance is still under way on :components.', ['components' => $named($maintenance->all())]);
        }

        return implode(' ', $lines);
    }

    /**
     * What happened, why, and what changes. Saved as a draft until it is published;
     * the mail to subscribers goes out once, and only when asked for.
     */
    public function postmortem(Request $request, Incident $incident, PostmortemNotifier $notifier)
    {
        $data = $request->validate([
            'happened' => ['nullable', 'string', 'max:20000'],
            'cause' => ['nullable', 'string', 'max:20000'],
            'changes' => ['nullable', 'string', 'max:20000'],
            'published' => ['sometimes', 'boolean'],
            'mail' => ['sometimes', 'boolean'],
        ]);
        if ($incident->isOpen()) {
            throw ValidationException::withMessages(['happened' => __('A postmortem is written once the incident is resolved.')]);
        }
        $publish = (bool) ($data['published'] ?? false);
        $incident->fill([
            'postmortem_happened' => $data['happened'] ?? null,
            'postmortem_cause' => $data['cause'] ?? null,
            'postmortem_changes' => $data['changes'] ?? null,
        ]);
        if ($publish && $incident->postmortem() === []) {
            throw ValidationException::withMessages(['happened' => __('Write at least one part before you publish.')]);
        }
        // The day it first went public stays, however often the text is polished.
        $incident->postmortem_published_at = $publish ? ($incident->postmortem_published_at ?? now()) : null;
        $incident->save();

        $queued = null;
        if ($publish && ($data['mail'] ?? false) && $incident->postmortem_mailed_at === null && $incident->visibility === 'public') {
            $queued = $notifier->queue($incident);
            // Only once something is on its way: with subscriptions off, or nobody
            // subscribed yet, the tick stays on offer for later.
            if ($queued > 0) {
                $incident->update(['postmortem_mailed_at' => now()]);
            }
        }

        return redirect()->to(PageUrls::route('admin.incidents.update-form', $incident))->with('status', match (true) {
            $queued === 0 => 'Postmortem published. Nobody was mailed: there are no subscribers for it, or subscriptions are off.',
            $queued !== null => trans_choice('Postmortem published and queued for :count subscriber.|Postmortem published and queued for :count subscribers.', $queued),
            $publish => 'Postmortem published.',
            // The tick only acts on publishing: say so instead of dropping it without a word.
            (bool) ($data['mail'] ?? false) => 'Postmortem saved as a draft. Nothing was sent: subscribers get it when you publish it with the tick on.',
            default => 'Postmortem saved as a draft.',
        });
    }

    /**
     * Pins or unpins: a pinned incident stays at the top of the public log, also
     * after it is resolved, until someone takes the pin off here.
     */
    public function pin(Request $request, Incident $incident)
    {
        $data = $request->validate(['pinned' => ['required', 'boolean']]);
        $incident->update(['pinned' => (bool) $data['pinned']]);

        return redirect()->to(PageUrls::route('admin.incidents'))->with('status', $incident->pinned
            ? __('Incident ":name" is pinned to the top of the status page.', ['name' => $incident->name])
            : __('Incident ":name" is no longer pinned.', ['name' => $incident->name]));
    }

    /** @return list<Component> the components a resolved incident could not put back to Operational */
    protected function postUpdate(Incident $incident, IncidentStatus $status, string $message): array
    {
        $held = DB::transaction(function () use ($incident, $status, $message) {
            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => $status,
                'message' => $message,
            ]);

            $incident->update([
                'status' => $status,
                'resolved_at' => $status === IncidentStatus::Resolved ? now() : null,
            ]);

            // Closing an incident puts its components back; leaving them red is
            // the single most common way a status page starts lying. Back to what
            // the incidents still open say, though, not blindly to Operational.
            return $status === IncidentStatus::Resolved ? ComponentRecovery::restore($incident) : [];
        });

        $this->webhook->incidentChanged($incident->fresh('components'), 'incident.updated');

        return $held;
    }

    /**
     * A published incident that was never true — a misconfigured check, a false
     * alarm — has to be removable. Without this the only way off the public page
     * was editing the database.
     */
    public function destroy(Incident $incident)
    {
        $name = $incident->name;
        $incident->delete();

        return redirect()->to(PageUrls::route('admin.incidents'))
            ->with('status', __('Incident ":name" deleted, along with its updates.', ['name' => $name]));
    }
}
