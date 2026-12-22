<?php

namespace App\Services;

use App\Enums\CheckType;
use App\Enums\ComponentStatus;
use App\Enums\Impact;
use App\Enums\IncidentStatus;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\ServerAgent;
use App\Models\ServerContainer;
use App\Models\ServerSample;
use App\Models\UptimeDay;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns probe results into component status and, where asked for, into incidents.
 * This is the part Cachet does not have: nobody has to press a button.
 */
class CheckRunner
{
    /** Consecutive healthy results before an auto-opened incident closes itself. */
    public const RECOVERY_STREAK = 3;

    public function __construct(protected Probe $probe, protected OutgoingWebhook $webhook) {}

    /**
     * @param  ?\Closure(Check, ProbeResult): void  $each  called with every check that ran
     * @return int number of checks executed
     */
    public function runDue(?\DateTimeInterface $now = null, ?\Closure $each = null): int
    {
        $now ??= now();
        $ran = 0;

        foreach (Check::with('component')->whereHas('component')->where('enabled', true)->get() as $check) {
            if (! $check->isDue($now) || ! $check->component?->enabled) {
                continue;
            }
            $result = $this->runOne($check, $now);
            $ran++;
            if ($each !== null) {
                $each($check, $result);
            }
        }

        return $ran;
    }

    public function runOne(Check $check, ?\DateTimeInterface $now = null): ProbeResult
    {
        $now ??= now();
        $probe = $this->probe->run($check);
        // One more try on the spot before a miss counts. Most single misses are a lost
        // packet between this server and the service, not the service, and each one
        // drew a blip on the page. Only for a check that was healthy: one that is
        // already failing is not asked twice, or a round of checks would take twice
        // as long during an outage. A heartbeat either called in or it did not.
        if (! $probe->ok && ! $probe->inconclusive && $check->consecutive_failures === 0 && ! $check->type->isPushed()) {
            $probe = $this->probe->run($check);
        }
        if ($check->type === CheckType::Ping) {
            app(Ping::class)->remember($probe, $check->interval_seconds);
        }
        $result = app(ProbeQuorum::class)->combine($check, $probe);

        if ($result->inconclusive) {
            // When this server could not measure at all, that says nothing about the component:
            // it stays as it was. Only locations that are waited for make it uncertain.
            if ($result !== $probe && $check->component->status !== ComponentStatus::UnderMaintenance) {
                $check->component->update(['status' => ComponentStatus::PerformanceIssues]);
            }
            if (! $check->type->isPushed()) {
                $check->update(['last_run_at' => $now]);
            }

            return $result;
        }
        if ($check->type === CheckType::Http) {
            $check->tls_expires_at = $result->tlsExpiresAt;
            $check->tls_warning = $result->tlsExpiresAt && $result->tlsExpiresAt <= now()->addDays(14) ? $result->message : null;
        }

        // Read before this run's own result is written: it is the reference for how
        // much wall time this evaluation stands for.
        $previousRun = CheckResult::where('component_id', $check->component_id)->max('checked_at');

        CheckResult::create([
            'component_id' => $check->component_id,
            'ok' => $result->ok,
            'latency_ms' => $result->latencyMs,
            'message' => $result->message,
            'checked_at' => $now,
        ]);

        if ($result->ok) {
            $check->consecutive_successes++;
            $check->consecutive_failures = 0;
        } else {
            $check->consecutive_failures++;
            $check->consecutive_successes = 0;
        }
        // A heartbeat's or an agent's last_run_at is owned by whoever reports in, not by the runner.
        if (! $check->type->isPushed()) {
            $check->last_run_at = $now;
        }
        $check->save();
        if ($check->type === CheckType::Http) {
            $this->webhook->certificateExpiring($check);
        }

        $this->recordUptime($check, $result, $now, $previousRun);
        $this->applyStatus($check, $result, $now);

        return $result;
    }

    protected function recordUptime(Check $check, ProbeResult $result, \DateTimeInterface $now, ?string $previousRun): void
    {
        $now = Carbon::instance($now)->utc();
        $dayStart = $now->copy()->startOfDay();
        // Preserve the existing observation cap and UTC midnight boundary.
        $since = $previousRun ? Carbon::parse($previousRun, 'UTC') : $now->copy()->subSeconds($check->interval_seconds);
        $since = $since->max($dayStart)->max($now->copy()->subSeconds($check->interval_seconds));
        $seconds = (int) max(0, $since->diffInSeconds($now));
        $windows = Maintenance::whereNotNull('started_at')->where('starts_at', '<', $now)->where('ends_at', '>', $since)
            ->whereHas('components', fn ($q) => $q->whereKey($check->component_id))
            ->with(['components' => fn ($q) => $q->whereKey($check->component_id)])->limit(2001)->get();
        if ($windows->count() > 2000) {
            return; // Too many windows to establish accurate eligible credit; keep raw evidence only.
        }
        $excluded = MaintenanceIntervals::excluded($windows, $check->component_id, $since, $now);
        // A manually held maintenance state has no reliable earlier boundary.
        if ($check->component->status === ComponentStatus::UnderMaintenance && $excluded === 0) {
            return;
        }
        $seconds = max(0, $seconds - $excluded);
        if ($seconds === 0) {
            return;
        }
        $day = UptimeDay::firstOrCreate(
            ['component_id' => $check->component_id, 'day' => $dayStart],
            ['up_seconds' => 0, 'down_seconds' => 0, 'worst_status' => ComponentStatus::Operational->value],
        );

        $column = $result->ok ? 'up_seconds' : 'down_seconds';
        $day->increment($column, $seconds);

        if (! $result->ok) {
            $down = $this->downStatus($check);
            if ($down === ComponentStatus::MajorOutage || $day->worst_status->value < $down->value) {
                $day->worst_status = $down;
                $day->save();
            }
        }
    }

    protected function applyStatus(Check $check, ProbeResult $result, \DateTimeInterface $now): void
    {
        $component = $check->component;

        // Planned work: a probe failing inside a running maintenance window is
        // expected, and must neither flip the component nor open an incident.
        if (! $result->ok && $component->status === ComponentStatus::UnderMaintenance && Maintenance::holds($component->id)) {
            return;
        }

        if (! $result->ok && $check->consecutive_failures >= $check->retries) {
            $down = $this->downStatus($check);
            if ($component->status !== $down) {
                $component->update(['status' => $down]);
                $this->openIncident($check, $result, $now);
            }

            return;
        }

        if (! $result->ok) {
            return;
        }

        // A passing check owns the status — including a hand-set "Degraded", which
        // the form says it will overwrite. Under maintenance is the one deliberate
        // state a probe cannot judge, so that stays until someone clears it. An
        // answer that came too slowly is not healthy either: see slowStatus().
        $status = $this->slowStatus($check, $result, $now) ?? $this->limitStatus($check, $now)
            ?? ($result->degraded ? ComponentStatus::PerformanceIssues : ComponentStatus::Operational);
        if (! in_array($component->status, [$status, ComponentStatus::UnderMaintenance], true)) {
            $component->update(['status' => $status]);
        }
        // Planned work colours no day, however slow it makes the answers.
        if ($status !== ComponentStatus::Operational && $component->status !== ComponentStatus::UnderMaintenance) {
            $this->markDay($check, $status, $now);
        }

        // Checked independently of the component status: the first healthy result
        // already flipped the component back, so nesting this inside that branch
        // meant the incident never closed.
        if ($check->consecutive_successes >= $this->recoveryStreak($check)) {
            $this->resolveIncident($check, $now);
        }
    }

    /**
     * A heartbeat that calls in has proved it is alive; the streak is hysteresis
     * against a flapping poll, and applying it here would keep a nightly backup
     * red for two more days after it demonstrably ran.
     */
    protected function recoveryStreak(Check $check): int
    {
        return in_array($check->type, [CheckType::Heartbeat, CheckType::Agent], true) ? 1 : self::RECOVERY_STREAK;
    }

    /** What a failed check shows: a major outage, or what the server chose for a stopped container. */
    protected function downStatus(Check $check): ComponentStatus
    {
        return $check->type === CheckType::Container
            ? ServerAgents::stoppedStatus(ServerContainer::with('agent')->where('component_id', $check->component_id)->first()?->agent)
            : ComponentStatus::MajorOutage;
    }

    /**
     * When the streak that this run completes began. An outage starts at the first
     * failed check, not at the one that made Pharos sure, and ends at the first good
     * one, not after the checks that confirmed it: opened on the second failure and
     * closed on the third success, a site that hung for two minutes read as four.
     * Looks back no further than the streak itself, so the record moves by a few
     * intervals at most.
     */
    protected function streakStart(Check $check, bool $ok, int $length, \DateTimeInterface $now): CarbonInterface
    {
        $start = Carbon::instance($now);
        foreach (CheckResult::recentFor($check->component_id, max(1, $length))->reverse() as $result) {
            // A result from before a pause belongs to another story: a gap ends the streak.
            if ($result->ok !== $ok || $result->checked_at->diffInSeconds($start, true) > 3 * $check->interval_seconds) {
                break;
            }
            $start = $result->checked_at;
        }

        return $start;
    }

    protected function openIncident(Check $check, ProbeResult $result, \DateTimeInterface $now): Incident
    {
        $since = $this->streakStart($check, false, $check->retries, $now);
        $down = $this->downStatus($check);

        $incident = DB::transaction(function () use ($check, $result, $since, $down) {
            $incident = Incident::create([
                'name' => CheckMessages::title($check, $result),
                'status' => IncidentStatus::Investigating,
                'impact' => $down === ComponentStatus::MajorOutage ? Impact::Major->value : Impact::Minor->value,
                'source' => 'check',
                // A hidden or switched off service keeps its outage off the public page.
                'visibility' => PublicComponents::automaticVisibility([$check->component_id]),
                'auto_resolve' => true,
                'grouping_key' => 'check:'.$check->component_id,
                'occurred_at' => $since,
            ]);

            $incident->components()->attach($check->component_id, [
                'status' => $down->value,
            ]);

            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => IncidentStatus::Investigating,
                'message' => CheckMessages::opened($check, $result),
                'automatic' => true,
                // At the start as well, so the course on the page begins where the duration does.
                'created_at' => $since,
            ]);

            return $incident;
        });

        $this->webhook->incidentChanged($incident->fresh('components'), 'incident.created');

        return $incident;
    }

    protected function resolveIncident(Check $check, \DateTimeInterface $now): void
    {
        $streak = $this->recoveryStreak($check);
        $this->closeIncident('check:'.$check->component_id, fn () => $this->streakStart($check, true, $streak, $now), fn () => CheckMessages::resolved($check, $streak), $now);
    }

    /**
     * The status a too slow answer holds the component at, or null when speed has
     * nothing to say. Judged on the response times this check stored anyway: a slow
     * answer never costs the service a second request. Enough slow answers in a row
     * open a Slow incident, RECOVERY_STREAK fast ones close it, and in between the
     * component stays where the limit put it, so one quick answer does not flip the
     * page to green and back.
     */
    protected function slowStatus(Check $check, ProbeResult $result, \DateTimeInterface $now): ?ComponentStatus
    {
        if ($check->slow_ms === null || ! in_array($check->type, [CheckType::Http, CheckType::Ping, CheckType::Tcp], true)) {
            return null;
        }
        $key = 'slow:'.$check->component_id;
        $open = Incident::where('grouping_key', $key)->where('auto_resolve', true)->whereNull('resolved_at')->exists();

        if ($open) {
            $fast = $this->speedStreak($check, false, self::RECOVERY_STREAK, $now);
            if ($fast === null) {
                return $check->slow_status;
            }
            $this->closeIncident($key, fn () => $fast->first()->checked_at, fn () => CheckMessages::fastAgain($check, self::RECOVERY_STREAK), $now);

            return null;
        }
        // Planned work is expected to be slow, and nobody opens an incident for it.
        if ($result->latencyMs <= $check->slow_ms || $check->component->status === ComponentStatus::UnderMaintenance) {
            return null;
        }
        $slow = $this->speedStreak($check, true, max(1, $check->slow_runs), $now);
        if ($slow === null) {
            return null;
        }
        $this->openSlowIncident($check, $slow);

        return $check->slow_status;
    }

    /**
     * The status the limits of a server hold it at, or null when they have nothing to say.
     * Like a slow check: a limit that held for "Too high for" minutes opens a Limit incident
     * (unless the server only changes its status), RECOVERY_STREAK reports under every limit
     * close it, and in between the server stays where the limit put it.
     */
    protected function limitStatus(Check $check, \DateTimeInterface $now): ?ComponentStatus
    {
        if ($check->type !== CheckType::Agent || ($agent = ServerAgent::where('component_id', $check->component_id)->first()) === null) {
            return null;
        }
        $limits = app(ServerLimits::class);
        $key = 'limit:'.$check->component_id;
        $breach = $limits->breach($agent, $now);
        $open = Incident::where('grouping_key', $key)->where('auto_resolve', true)->whereNull('resolved_at')->latest('occurred_at')->first();

        if ($open !== null) {
            if ($breach !== null) {
                return $breach['status'];
            }
            if (! $limits->calm($agent, self::RECOVERY_STREAK)) {
                return ComponentStatus::tryFrom((int) $open->components()->whereKey($check->component_id)->first()?->pivot?->getAttribute('status')) ?? ComponentStatus::PerformanceIssues;
            }
            $this->closeIncident($key, fn () => $this->calmSince($check, $now), fn () => CheckMessages::underLimits($check, self::RECOVERY_STREAK), $now);

            return null;
        }
        if ($breach === null || $check->component->status === ComponentStatus::UnderMaintenance) {
            return null;
        }
        if ($agent->too_high_incident) {
            $this->openLimitIncident($check, $agent, $breach);
        }

        return $breach['status'];
    }

    /** When the run of reports under every limit began: the first of the last RECOVERY_STREAK. */
    protected function calmSince(Check $check, \DateTimeInterface $now): CarbonInterface
    {
        $first = ServerSample::where('component_id', $check->component_id)
            ->orderByDesc('reported_at')->orderByDesc('id')->offset(self::RECOVERY_STREAK - 1)->first();

        return $first !== null ? $first->reported_at : Carbon::instance($now);
    }

    /** @param  array{measure: string, status: ComponentStatus, since: int, limit: int}  $breach */
    protected function openLimitIncident(Check $check, ServerAgent $agent, array $breach): void
    {
        $since = Carbon::createFromTimestampUTC($breach['since']);

        $incident = DB::transaction(function () use ($check, $agent, $breach, $since) {
            $incident = Incident::create([
                'name' => CheckMessages::limitTitle($check, $breach['measure'], $breach['limit']),
                'status' => IncidentStatus::Investigating,
                'impact' => $breach['status'] === ComponentStatus::PartialOutage ? Impact::Major->value : Impact::Minor->value,
                'source' => 'check',
                'visibility' => PublicComponents::automaticVisibility([$check->component_id]),
                'auto_resolve' => true,
                'grouping_key' => 'limit:'.$check->component_id,
                'occurred_at' => $since,
            ]);
            $incident->components()->attach($check->component_id, ['status' => $breach['status']->value]);
            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => IncidentStatus::Investigating,
                'message' => CheckMessages::aboveLimit($check, $breach['measure'], $breach['limit'], (int) $agent->too_high_minutes, $agent->last[$breach['measure']] ?? null),
                'automatic' => true,
                'created_at' => $since,
            ]);

            return $incident;
        });

        $this->webhook->incidentChanged($incident->fresh('components'), 'incident.created');
    }

    /**
     * The last $length results when every one of them answered and was slow (or
     * fast), oldest first; null otherwise. A result from before a pause belongs to
     * another story, as in streakStart().
     *
     * @return Collection<int, CheckResult>|null
     */
    protected function speedStreak(Check $check, bool $slow, int $length, \DateTimeInterface $now): ?Collection
    {
        $recent = CheckResult::recentFor($check->component_id, $length);
        $after = Carbon::instance($now)->subSeconds(3 * $check->interval_seconds * $length);

        return $recent->count() === $length && $recent->every(fn (CheckResult $r) => $r->ok && $r->latency_ms !== null
            && ($r->latency_ms > $check->slow_ms) === $slow && $r->checked_at >= $after) ? $recent : null;
    }

    /** @param  Collection<int, CheckResult>  $streak the slow answers that made Pharos sure */
    protected function openSlowIncident(Check $check, Collection $streak): void
    {
        $since = $streak->first()->checked_at;

        $incident = DB::transaction(function () use ($check, $streak, $since) {
            $incident = Incident::create([
                'name' => __(':component is responding slowly', ['component' => $check->component->name], Localization::page()),
                'status' => IncidentStatus::Investigating,
                'impact' => Impact::Minor->value,
                'source' => 'check',
                'visibility' => PublicComponents::automaticVisibility([$check->component_id]),
                'auto_resolve' => true,
                'grouping_key' => 'slow:'.$check->component_id,
                'occurred_at' => $since,
            ]);
            $incident->components()->attach($check->component_id, ['status' => $check->slow_status->value]);
            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => IncidentStatus::Investigating,
                'message' => CheckMessages::slow($check, (int) round($streak->avg('latency_ms')), $streak->count()),
                'automatic' => true,
                'created_at' => $since,
            ]);

            return $incident;
        });

        $this->webhook->incidentChanged($incident->fresh('components'), 'incident.created');
    }

    /** A slow spell colours its day in the uptime bar, and costs no uptime: the service answered. */
    protected function markDay(Check $check, ComponentStatus $status, \DateTimeInterface $now): void
    {
        $day = UptimeDay::where('component_id', $check->component_id)->where('day', Carbon::instance($now)->utc()->startOfDay())->first();
        if ($day && $day->worst_status->value < $status->value) {
            $day->update(['worst_status' => $status]);
        }
    }

    /**
     * Closes the open automatic incident with this key, when there is one. This runs
     * on every healthy check, so when it ends and what it says are only worked out
     * once there is an incident to close.
     *
     * @param  \Closure(): CarbonInterface  $ended
     * @param  \Closure(): string  $words
     */
    protected function closeIncident(string $key, \Closure $ended, \Closure $words, \DateTimeInterface $now): void
    {
        $incident = Incident::where('grouping_key', $key)
            ->where('auto_resolve', true)
            ->whereNull('resolved_at')
            ->latest('occurred_at')
            ->first();

        if (! $incident) {
            return;
        }

        $until = $ended();
        $message = $words();
        // Someone still wrote about it after the first good check, or it would end before
        // it began: then it ends now, so "resolved" never sits before what came after it.
        $lastWord = $incident->updates()->max('created_at');
        if ($until->lt($incident->occurred_at) || ($lastWord && $until->lt(Carbon::parse($lastWord, 'UTC')))) {
            $until = Carbon::instance($now);
        }

        DB::transaction(function () use ($incident, $until, $message) {
            $incident->update(['status' => IncidentStatus::Resolved, 'resolved_at' => $until]);

            IncidentUpdate::create([
                'incident_id' => $incident->id,
                'status' => IncidentStatus::Resolved,
                'message' => $message,
                'automatic' => true,
                'created_at' => $until,
            ]);
        });

        $this->webhook->incidentChanged($incident->fresh('components'), 'incident.updated');
    }
}
