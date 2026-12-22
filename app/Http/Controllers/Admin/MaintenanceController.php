<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\Maintenance;
use App\Models\MaintenanceSeries;
use App\Services\Clock;
use App\Services\DisplayZone;
use App\Services\MaintenanceScheduler;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\RepeatingMaintenance;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MaintenanceController extends Controller
{
    /** The windows a form lists ahead, and the dates a card names after its own. */
    private const AHEAD = 4;

    /** The fields of the form that are columns of the window itself. */
    private const WINDOW = ['title', 'message', 'starts_at', 'ends_at', 'announce_minutes'];

    public function __construct(protected RepeatingMaintenance $repeating) {}

    public function index()
    {
        $open = Maintenance::with(['components', 'series'])->visible()->orderBy('starts_at')->get();
        $skipped = $open->pluck('series')->filter()->unique('id')->mapWithKeys(fn (MaintenanceSeries $s) => [$s->id => $this->repeating->skipped($s)]);
        $past = Maintenance::with('components')
            ->where(fn ($q) => $q->whereNotNull('cancelled_at')->orWhereNotNull('completed_at')->orWhere('ends_at', '<=', now()))
            // Still on the card of its series, where it can be put back.
            ->whereNotIn('id', $skipped->flatten(1)->pluck('window.id')->filter()->all())
            ->latest('starts_at')->paginate(15)->withQueryString();

        return view('admin.maintenance', [
            'open' => $open,
            // Per window: what comes after it, and one more to know whether it goes on.
            'then' => $open->mapWithKeys(fn (Maintenance $m) => [$m->id => $m->series?->after($m->occurrence_on, self::AHEAD) ?? []]),
            'skipped' => $skipped,
            'past' => $past,
            'canEditPage' => request()->user()->canEditPage(app(PageContext::class)->id()),
        ]);
    }

    public function create()
    {
        return $this->form(new Maintenance([
            'announce_minutes' => 1440,
            'starts_at' => now()->addDay()->setTime(22, 0),
            'ends_at' => now()->addDay()->setTime(23, 59),
        ]));
    }

    public function edit(Maintenance $maintenance)
    {
        abort_unless($maintenance->isOpen(), 404);
        $this->readInZoneOf($maintenance);

        return $this->form($maintenance->load('components'));
    }

    /** What the form would plan, for the list in it: the rule is worked out here only. */
    public function windows(Request $request)
    {
        $maintenance = $request->filled('maintenance') ? Maintenance::findOrFail($request->integer('maintenance')) : null;
        $this->readInZoneOf($maintenance);
        $request->validate(['starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'], 'repeat' => ['required', Rule::in(['week', 'month'])]]);
        [$start, $end] = [$this->moment($request->input('starts_at')), $this->moment($request->input('ends_at'))];
        $days = $this->monthDays($maintenance, $start);
        // Another start can take the chosen day of the month off the list.
        if ($request->input('repeat') === 'month' && ! isset($days[$request->string('month_day')->value()])) {
            $request->merge(['month_day' => 'day']);
        }
        $series = $this->repeating->draft($this->rule($request, $start, $maintenance), $start, $end, $maintenance);

        return response()->json([
            'month_days' => collect($days)->map(fn (string $words, string $value) => [$value, $words])->values(),
            'windows' => collect($this->upcoming($series, $start, $end, $maintenance))->map(fn (array $slot) => [$slot['date'], $this->span($slot['start'], $slot['end'])]),
            'help' => ($series->month_day === 'day' && $series->first_start->day > 28 ? __('A month without day :day uses its last day.', ['day' => $series->first_start->day]).' ' : '')
                .__('The clock time stays the same when summer time starts or ends. Every window is announced with the same lead time.'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $series = $this->series($request, $data, null);
        $maintenance = DB::transaction(function () use ($data, $series) {
            if ($series !== null) {
                return $this->repeating->begin($series, collect($data)->only(['title', 'message', 'announce_minutes'])->all(), $data['components'] ?? [], $data['skip'] ?? []);
            }
            $maintenance = Maintenance::create(collect($data)->only(self::WINDOW)->all());
            $maintenance->components()->sync($data['components'] ?? []);

            return $maintenance;
        });

        return redirect()->to(PageUrls::route('admin.maintenance'))
            ->with('status', __('Maintenance ":title" scheduled.', ['title' => $maintenance->title ?? $data['title']]));
    }

    public function update(Request $request, Maintenance $maintenance)
    {
        abort_unless($maintenance->isOpen(), 404);
        $this->readInZoneOf($maintenance);
        $data = $this->validated($request, $maintenance);
        $series = $this->series($request, $data, $maintenance);
        DB::transaction(function () use ($maintenance, $data, $series) {
            $started = $maintenance->started_at !== null;
            $attributes = collect($data)->only(self::WINDOW)->all();
            // New times after the announcement: announce again, with the right ones.
            if (! $started && $maintenance->announced_at !== null
                && (! $maintenance->starts_at->equalTo($data['starts_at']) || ! $maintenance->ends_at->equalTo($data['ends_at']))) {
                $attributes['announced_at'] = null;
            }
            $maintenance->update($attributes);
            if (! $started) {
                $maintenance->components()->sync($data['components'] ?? []);
                $this->repeat($maintenance, $data, $series);
            }
        });

        return redirect()->to(PageUrls::route('admin.maintenance'))
            ->with('status', __('Maintenance ":title" saved.', ['title' => $maintenance->title]));
    }

    public function cancel(Maintenance $maintenance, MaintenanceScheduler $scheduler)
    {
        $skips = $maintenance->state() === 'scheduled' && $maintenance->repeats();
        if (! $scheduler->cancel($maintenance)) {
            throw ValidationException::withMessages(['maintenance' => 'This maintenance is already over or cancelled.']);
        }
        if ($skips) {
            return $this->saved($maintenance);
        }

        return redirect()->to(PageUrls::route('admin.maintenance'))
            ->with('status', __('Maintenance ":title" cancelled. Affected components are back to how they were.', ['title' => $maintenance->title]));
    }

    public function putBack(Request $request, Maintenance $maintenance)
    {
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];
        if ($maintenance->series === null || ! DB::transaction(fn () => $this->repeating->putBack($maintenance->series, $date))) {
            throw ValidationException::withMessages(['maintenance' => 'This maintenance is already over or cancelled.']);
        }

        return $this->saved($maintenance);
    }

    public function stop(Maintenance $maintenance)
    {
        DB::transaction(fn () => $this->repeating->stop($maintenance));

        return $this->saved($maintenance);
    }

    protected function saved(Maintenance $maintenance)
    {
        return redirect()->to(PageUrls::route('admin.maintenance'))
            ->with('status', __('Maintenance ":title" saved.', ['title' => $maintenance->title]));
    }

    /** After the window itself was saved: what its series does with it. $series is null when it does not repeat (any more). */
    protected function repeat(Maintenance $maintenance, array $data, ?MaintenanceSeries $series): void
    {
        if (! isset($data['repeat'])) {
            return;
        }
        if ($series === null) {
            $this->repeating->stop($maintenance);

            return;
        }
        $skipped = $data['skip'] ?? [];
        // Another rhythm or last day cannot be for one window.
        if ($maintenance->series === null || ($data['scope'] ?? 'one') === 'later' || $series->isDirty(['frequency', 'every', 'month_day', 'until'])) {
            $this->repeating->changeFrom($maintenance, $series, $data['components'] ?? [], $skipped);

            return;
        }
        $from = (string) $maintenance->occurrence_on;
        $this->repeating->syncSkipped($maintenance->series, $from, array_filter($skipped, fn (string $day) => $day >= $from));
    }

    /** The series in the form, or null when it says the window does not repeat. */
    protected function series(Request $request, array $data, ?Maintenance $maintenance): ?MaintenanceSeries
    {
        if (! in_array($data['repeat'] ?? 'no', ['week', 'month'], true)) {
            return null;
        }
        $rule = $this->rule($request, $data['starts_at'], $maintenance);
        $series = $this->repeating->draft($rule, $data['starts_at'], $data['ends_at'], $maintenance);
        if ($data['starts_at']->diffInDays($data['ends_at']) >= $series->shortestGap()) {
            throw ValidationException::withMessages(['ends_at' => __('The window has to end before the next one starts.')]);
        }
        $ahead = $this->upcoming($series, $data['starts_at'], $data['ends_at'], $maintenance);
        if ($ahead === []) {
            throw ValidationException::withMessages(['until' => __('The last day is before the first window.')]);
        }
        // With a last day, skipping can leave nothing; an open end always has a next one.
        if ($maintenance === null && $series->fill(['skipped' => $data['skip'] ?? []])->after(null, 1) === []) {
            throw ValidationException::withMessages(['skip' => __('Every window is skipped, so there is nothing to schedule.')]);
        }

        return $series;
    }

    /** @return array{frequency: string, every: int, month_day: ?string, until: ?string} */
    protected function rule(Request $request, CarbonImmutable $start, ?Maintenance $maintenance): array
    {
        $data = $request->validate([
            'repeat' => ['required', Rule::in(['week', 'month'])],
            'every' => ['exclude_unless:repeat,week', 'required', 'integer', Rule::in(array_keys(MaintenanceSeries::WEEKS))],
            'month_day' => ['exclude_unless:repeat,month', 'required', Rule::in(array_keys($this->monthDays($maintenance, $start)))],
            'stop' => ['nullable', Rule::in(['never', 'date'])],
            'until' => ['exclude_unless:stop,date', 'required', 'date_format:Y-m-d'],
        ]);

        return ['frequency' => $data['repeat'], 'every' => (int) ($data['every'] ?? 1), 'month_day' => $data['month_day'] ?? null, 'until' => $data['until'] ?? null];
    }

    /**
     * The next windows of a series that is not saved yet, skipped ones included:
     * the one in the form, then what the rule gives after it.
     *
     * @return list<array{date: string, start: CarbonImmutable, end: CarbonImmutable}>
     */
    protected function upcoming(MaintenanceSeries $series, CarbonImmutable $start, CarbonImmutable $end, ?Maintenance $maintenance): array
    {
        $kept = $maintenance?->series !== null && ! $series->isDirty(['first_start', 'first_end']);
        $date = $kept ? (string) $maintenance->occurrence_on : $start->setTimezone($series->timezone)->format('Y-m-d');
        if ($series->until !== null && $date > $series->until) {
            return [];
        }
        $ahead = [['date' => $date, 'start' => $start->setTimezone(Clock::timezone()), 'end' => $end->setTimezone(Clock::timezone())]];
        foreach ($series->slots($date) as $slot) {
            $ahead[] = $slot;
            if (count($ahead) === self::AHEAD) {
                break;
            }
        }

        return $ahead;
    }

    /** @return array<string, string> */
    protected function monthDays(?Maintenance $maintenance, CarbonImmutable $start): array
    {
        $day = $start->setTimezone(Clock::timezone());
        $series = $maintenance?->series;
        $keeps = $series?->month_day === 'day' && $maintenance->occurrence_on === $day->format('Y-m-d');

        return MaintenanceSeries::monthDays($day, $keeps ? $series->first_start->day : null);
    }

    /** "Wed 6 Jan 2027, 02:00 to 04:00", the year only when it is not this one. */
    protected function span(CarbonImmutable $start, CarbonImmutable $end): string
    {
        $day = fn (CarbonImmutable $time) => $time->translatedFormat($time->year === Clock::now()->year ? 'D j M, H:i' : 'D j M Y, H:i');

        return __(':start to :end', ['start' => $day($start), 'end' => $end->isSameDay($start) ? $end->format('H:i') : $day($end)]);
    }

    /** The form of a series speaks the zone the series runs in, whoever opens it: "day 1 at 02:00" is only true there. */
    protected function readInZoneOf(?Maintenance $maintenance): void
    {
        if ($maintenance?->series !== null) {
            app(DisplayZone::class)->set($maintenance->series->timezone);
        }
    }

    /** A datetime-local value is the customer's wall time, the same way the cast reads it. */
    protected function moment(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $value, Clock::timezone())->utc();
    }

    protected function form(Maintenance $maintenance)
    {
        $series = $maintenance->series;

        return view('admin.maintenance-form', [
            'maintenance' => $maintenance,
            'series' => $series,
            'monthDays' => $this->monthDays($maintenance, $maintenance->starts_at),
            'skipped' => (array) old('skip', array_values(array_filter($series->skipped ?? [], fn (string $day) => $day >= $maintenance->occurrence_on))),
            'later' => $series?->after($maintenance->occurrence_on, 2) ?? [],
            'components' => Component::with('group')->orderBy('position')->get(),
            'selected' => old('components', $maintenance->exists ? $maintenance->components->pluck('id')->all() : []),
        ]);
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Maintenance $maintenance): array
    {
        $started = $maintenance?->started_at !== null;
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'message' => ['nullable', 'string', 'max:5000'],
            'starts_at' => [$started ? 'exclude' : 'required', 'date'],
            'ends_at' => ['required', 'date', ...($started ? [] : ['after:starts_at'])],
            'announce_minutes' => [$started ? 'exclude' : 'required', 'integer', Rule::in(array_keys(Maintenance::LEAD_TIMES))],
            'components' => [$started ? 'exclude' : 'sometimes', 'array'],
            'components.*' => $started ? ['exclude'] : ['integer', 'distinct', Rule::exists('components', 'id')->where('status_page_id', app(PageContext::class)->id())],
            'repeat' => [$started ? 'exclude' : 'sometimes', Rule::in(['no', 'week', 'month'])],
            'scope' => [$started ? 'exclude' : 'sometimes', Rule::in(['one', 'later'])],
            'skip' => [$started ? 'exclude' : 'sometimes', 'array', 'max:60'],
            'skip.*' => $started ? ['exclude'] : ['string', 'distinct', 'date_format:Y-m-d'],
        ], ['ends_at.after' => 'The end has to be after the start.']);
        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = $this->moment($data[$field]);
            }
        }
        $start = $data['starts_at'] ?? $maintenance?->starts_at;
        if ($data['ends_at']->lte(now()) || ($start !== null && $data['ends_at']->lte($start))) {
            throw ValidationException::withMessages(['ends_at' => 'The end has to be after the start, and still to come.']);
        }

        return $data;
    }
}
