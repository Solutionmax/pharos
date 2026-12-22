<?php

namespace App\Services;

use App\Models\Component;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\UptimeDay;
use App\Support\Duration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Calendar months in UTC: daily rollups cannot establish local intraday boundaries. */
class MonthlyUptimeReport
{
    public function month(Request $request): string
    {
        $month = $request->validate(['month' => ['sometimes', 'date_format:Y-m']])['month'] ?? now('UTC')->format('Y-m');
        if ($month < '2000-01' || $month > now('UTC')->format('Y-m')) {
            throw ValidationException::withMessages(['month' => __('Choose a month between January 2000 and this month.')]);
        }

        return $month;
    }

    public function build(string $month, bool $public = true): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC');
        $end = $start->addMonth()->min(CarbonImmutable::now('UTC'));
        $query = $public ? PublicComponents::reported() : PublicComponents::inPageOrder(Component::query());
        $components = $query->with('group:id,name')->limit(501)->get();
        if ($components->count() > 500) {
            throw ValidationException::withMessages(['month' => __('Reports support up to 500 components per page. Split this page to report all components.')]);
        }
        $totals = UptimeDay::whereIn('component_id', $components->modelKeys())->where('day', '>=', $start)->where('day', '<', $start->addMonth())
            ->groupBy('component_id')->selectRaw('component_id, SUM(up_seconds) as up_seconds, SUM(down_seconds) as down_seconds')->get()->keyBy('component_id');
        $windows = Maintenance::with('components')->whereNotNull('started_at')->where('starts_at', '<', $end)->where('ends_at', '>', $start)->limit(2001)->get();
        if ($windows->count() > 2000) {
            throw ValidationException::withMessages(['month' => __('This month has too many maintenance windows to report accurately.')]);
        }
        $elapsed = max(0, (int) $start->diffInSeconds($end));
        $rows = [];
        foreach ($components as $component) {
            $up = (int) ($totals->get($component->id)->up_seconds ?? 0);
            $down = (int) ($totals->get($component->id)->down_seconds ?? 0);
            $excluded = MaintenanceIntervals::excluded($windows, $component->id, $start, $end);
            $eligible = max(0, $elapsed - $excluded);
            $measured = $up + $down;
            $rows[] = ['id' => $component->id, 'name' => $component->name, 'group_id' => $component->component_group_id, 'group' => $component->group?->name, 'up_seconds' => $up, 'down_seconds' => $down,
                'uptime' => $measured > 0 ? round($up / $measured * 100, 2) : null,
                'coverage' => $eligible > 0 ? round(min(100, $measured / $eligible * 100), 2) : null,
                'excluded_seconds' => $excluded, 'unobserved_seconds' => max(0, $eligible - $measured)];
        }

        return ['month' => $month, 'timezone' => 'UTC', 'rows' => $rows, 'elapsed_seconds' => $elapsed];
    }

    /**
     * What a visitor reads beside the numbers: the day measuring began when the
     * month was not measured whole (or is still under way), whether planned
     * maintenance was left out, and the public incidents of each service.
     *
     * @return array{measured: bool, since: ?CarbonImmutable, maintenance: bool, incidents: array<int, int>}
     */
    public function visitorNotes(array $report): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $report['month'], 'UTC');
        $ids = array_column($report['rows'], 'id');
        $first = UptimeDay::whereIn('component_id', $ids)->where('day', '>=', $start)->where('day', '<', $start->addMonth())
            ->whereRaw('up_seconds + down_seconds > 0')->min('day');
        $since = $first ? CarbonImmutable::parse($first, 'UTC')->startOfDay() : null;
        $whole = $since?->equalTo($start) && $report['month'] !== now('UTC')->format('Y-m');

        return [
            'measured' => $since !== null,
            'since' => $whole ? null : $since,
            'maintenance' => array_sum(array_column($report['rows'], 'excluded_seconds')) > 0,
            'incidents' => $this->incidentsPerService($ids, $start, publicOnly: true),
            // Incidents of this month whose postmortem is out, for the links under the table.
            'postmortems' => Incident::public()->whereNotNull('postmortem_published_at')
                ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $start->addMonth())
                ->oldest('occurred_at')->limit(100)->get()->filter->postmortemPublished()->values(),
        ];
    }

    /**
     * The incidents that began in the month, per service; a service without any counts 0.
     *
     * @param  list<int>  $ids
     * @return array<int, int> keyed by component id
     */
    private function incidentsPerService(array $ids, CarbonImmutable $start, bool $publicOnly): array
    {
        return Component::whereKey($ids)->orderBy('id')
            ->withCount(['incidents' => fn ($query) => $query->when($publicOnly, fn ($query) => $query->public())
                ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $start->addMonth())])
            ->pluck('incidents_count', 'id')->all();
    }

    /**
     * What the admin reads around the rows: the month as one figure (the measured
     * seconds of every service together, the rule each row uses), the share of the
     * month that was measured, the incidents that began in it, and per service one
     * entry per day of the month. The PDF shows the same; a visitor's copy counts
     * only the public incidents.
     *
     * @return array{uptime: ?float, down_seconds: int, with_data: int, with_downtime: int, measured: ?float, incidents: int, service_incidents: array<int, int>, days: array<int, list<array{day: string, tone: string, pct: ?float}>>}
     */
    public function adminNotes(array $report, bool $publicIncidents = false): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $report['month'], 'UTC');
        $up = (int) array_sum(array_column($report['rows'], 'up_seconds'));
        $down = (int) array_sum(array_column($report['rows'], 'down_seconds'));
        // Per row, so a service measured twice in an hour cannot hide one that was not measured at all.
        $eligible = $measured = 0;
        foreach ($report['rows'] as $row) {
            $wanted = max(0, $report['elapsed_seconds'] - $row['excluded_seconds']);
            $eligible += $wanted;
            $measured += min($wanted, $row['up_seconds'] + $row['down_seconds']);
        }

        return [
            'uptime' => $up + $down > 0 ? round($up / ($up + $down) * 100, 2) : null,
            'down_seconds' => $down,
            'with_data' => count(array_filter($report['rows'], fn (array $row) => $row['uptime'] !== null)),
            'with_downtime' => count(array_filter($report['rows'], fn (array $row) => $row['down_seconds'] > 0)),
            // Cut off, not rounded: 100% is said only when nothing is missing.
            'measured' => $eligible > 0 ? (float) (intdiv($measured * 1000, $eligible) / 10) : null,
            // Every incident of this page, internal ones too, unless a visitor reads it.
            'incidents' => Incident::query()->when($publicIncidents, fn ($query) => $query->public())
                ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $start->addMonth())->count(),
            'service_incidents' => $this->incidentsPerService(array_column($report['rows'], 'id'), $start, $publicIncidents),
            'days' => $this->days($report),
        ];
    }

    /**
     * Per service every day of the month, oldest first, from the daily roll-up:
     * the tone the 90 day bars give a day by the minutes it lost, "n" for a day
     * nothing was measured and "ahead" for a day that has yet to come.
     *
     * @return array<int, list<array{day: string, tone: string, pct: ?float}>> keyed by component id
     */
    public function days(array $report): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $report['month'], 'UTC');
        $today = CarbonImmutable::now('UTC')->format('Y-m-d');
        $ids = array_column($report['rows'], 'id');
        $measured = [];
        // Plain rows: a month of 500 services is 15,500 of them, and nothing here needs a model.
        $rows = UptimeDay::query()->toBase()->whereIn('component_id', $ids)->where('day', '>=', $start)->where('day', '<', $start->addMonth())
            ->get(['component_id', 'day', 'up_seconds', 'down_seconds']);
        foreach ($rows as $row) {
            $measured[(int) $row->component_id][substr((string) $row->day, 0, 10)] = [(int) $row->up_seconds, (int) $row->down_seconds];
        }

        $days = [];
        foreach ($ids as $id) {
            $days[$id] = [];
            for ($day = $start; $day->lt($start->addMonth()); $day = $day->addDay()) {
                $key = $day->format('Y-m-d');
                [$up, $down] = $measured[$id][$key] ?? [0, 0];
                $known = $up + $down > 0;
                $days[$id][] = [
                    'day' => $key,
                    'tone' => match (true) {
                        $key > $today => 'ahead',
                        $known => StatusTimeline::dayTone($down / 60),
                        default => 'n',
                    },
                    'pct' => $known ? round($up / ($up + $down) * 100, 2) : null,
                ];
            }
        }

        return $days;
    }

    /** Downtime the way a person says it: "none", "6 min", "1 h 12 min", "2 d 3 h". */
    public static function downtime(int $seconds): string
    {
        return $seconds <= 0 ? __('none') : Duration::human($seconds);
    }
}
