<?php

namespace App\Http\Controllers;

use App\Enums\ComponentStatus;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\User;
use App\Services\Branding;
use App\Services\Clock;
use App\Services\Hero\CoreScene;
use App\Services\Hero\HorizonScene;
use App\Services\Hero\LineScene;
use App\Services\Hero\PreviewSample;
use App\Services\HeroStyle;
use App\Services\PublicComponents;
use App\Services\StatusTimeline;
use App\Services\Uptime;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class StatusPageController extends Controller
{
    /** Far beyond any real history, and small enough that page × span never overflows. */
    public const MAX_PAGE = 10000;

    /** A pin is for the one or two things people should read first; more than this is a second log. */
    public const MAX_PINNED = 5;

    public function __construct(protected Uptime $uptime, protected Branding $branding) {}

    public function show(Request $request)
    {
        // Nobody has finished installing yet, and the public page carries no link
        // to the admin — so the domain they just pointed here is the only clue
        // they have. Once an account exists this never fires again.
        if (! User::exists()) {
            return redirect()->route('admin.install');
        }

        // ?page=2 is the previous span of days, ?page=3 the one before that. Only
        // whole numbers from 1: anything else is a mistyped link, not a page.
        $page = $request->query('page', '1');
        abort_unless(is_string($page) && ctype_digit($page) && (int) $page >= 1 && (int) $page <= self::MAX_PAGE, 404);

        return $this->render(
            modules: $this->branding->modules(),
            theme: $this->branding->theme(),
            days: (int) Setting::get('page.incident_days', 5),
            chrome: true,
            page: (int) $page,
            heroStyle: HeroStyle::current(),
        );
    }

    /**
     * The same page rendered from unsaved form values, for the preview beside the
     * form on the Status page screen. Behind auth, and it writes nothing: what you
     * see here is the real template, not a mock-up of it.
     */
    public function preview(Request $request)
    {
        // Read the array directly rather than through dotted keys: PHP turns a dot
        // in a query parameter name into an underscore, and Laravel reads a dot as
        // nesting. Neither survives "page.show_overall".
        $flags = $request->query('m', []);
        $flags = is_array($flags) ? $flags : [];

        $modules = [];
        foreach (array_keys(Branding::MODULES) as $key) {
            $modules[$key] = ($flags[$key] ?? '0') === '1';
        }

        $theme = $request->query('theme', 'system');

        $groupFlags = $request->query('g', []);
        $groupFlags = is_array($groupFlags) ? $groupFlags : [];
        $hidden = array_keys(array_filter($groupFlags, fn ($on) => $on !== '1'));

        // What customers will see, so in the installation zone even when the admin
        // looking at the preview reads the rest of the admin in a zone of their own.
        $page = Clock::withInstallationZone(fn () => (string) $this->render(
            modules: $modules,
            theme: in_array($theme, ['system', 'light', 'dark'], true) ? $theme : 'system',
            days: max(1, min(30, (int) $request->query('days', 5))),
            chrome: false,
            hiddenGroups: array_map('strval', $hidden),
            heroStyle: HeroStyle::valid($request->query('hero', HeroStyle::current())),
            sample: in_array($request->query('state'), HeroStyle::SAMPLES, true) ? $request->query('state') : null,
        ));

        // Every other page refuses to be framed (SecurityHeaders). This one is
        // built to sit in the Status page screen's iframe, so it alone allows its own
        // origin; the middleware leaves headers that are already set untouched.
        return response($page)->withHeaders([
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => SecurityHeaders::policy("'self'"),
        ]);
    }

    /**
     * The saved page for the fallback copy (FallbackCopy): the real template
     * without the parts that need this server, the subscribe form, the admin bar
     * and the pager. StaticPage then removes the scripts and inlines the rest.
     */
    public function snapshot(): string
    {
        return (string) $this->render(
            modules: array_merge($this->branding->modules(), ['page.show_subscribe' => false]),
            theme: $this->branding->theme(),
            days: (int) Setting::get('page.incident_days', 5),
            chrome: false,
            heroStyle: HeroStyle::current(),
        );
    }

    protected function render(array $modules, string $theme, int $days, bool $chrome, ?array $hiddenGroups = null, int $page = 1, string $heroStyle = HeroStyle::CLASSIC, ?string $sample = null)
    {
        // Core and Horizon draw from the services even where the list of them is switched off.
        $heroStyle = $modules['page.show_overall'] ? $heroStyle : HeroStyle::CLASSIC;
        $needServices = $modules['page.show_services'] || in_array($heroStyle, [HeroStyle::CORE, HeroStyle::HORIZON], true);

        $groups = $needServices
            ? ComponentGroup::with(['components' => fn ($q) => $q->where('enabled', true)->with('check', 'serverAgent')])
                ->where('visible', true)
                ->orderBy('position')->orderBy('id')->get()
            : collect();

        // Per-service overrides, used by the preview so a single service can be
        // switched off without saving anything.
        if ($hiddenGroups !== null) {
            $groups = $groups->reject(fn ($group) => in_array((string) $group->id, $hiddenGroups, true));
        }

        // Components that are in no service at all. They are still published —
        // "Ungrouped" is the default on the component form, and deleting a
        // service drops its components here on purpose.
        $loose = $needServices
            ? Component::with('check', 'serverAgent')->whereNull('component_group_id')->where('enabled', true)
                ->orderBy('position')->orderBy('id')->get()
            : collect();

        // Uptime is needed for the headline percentage even when the per-component
        // bars are switched off, so it comes from every enabled component —
        // including the ungrouped ones, which used to be missing from the maths.
        // Only what the visitor can see: a red component in a hidden service
        // must not turn the headline red without anything on the page to explain it.
        $all = Component::where('enabled', true)
            ->where(fn ($q) => $q->whereNull('component_group_id')
                ->orWhereHas('group', fn ($g) => $g->where('visible', true)))
            ->get();

        if ($hiddenGroups !== null) {
            $all = $all->reject(fn ($c) => in_array((string) $c->component_group_id, $hiddenGroups, true));
        }

        // One query for all of them, and the percentage from the bar in hand:
        // this used to be two queries per component on the busiest page.
        $bars = $this->uptime->barsFor($all);
        $percentages = array_map($this->uptime->percentageOf(...), $bars);

        $overall = Uptime::average($percentages);

        $now = Clock::now();
        $publicComponents = fn ($q) => $q->whereIn('components.id', PublicComponents::query()->select('id'));

        // Every open incident leads the log under Ongoing, however old: a component
        // can stay red for longer than the window, and the page must never show a
        // red service without the incident that explains it. The days below hold
        // only what is over, so nothing appears twice.
        $open = $modules['page.show_incidents']
            ? Incident::public()->whereNull('resolved_at')
                ->with(['updates', 'components' => $publicComponents])->orderByDesc('occurred_at')->get()
            : collect();

        // Planned work of this page that is still to come or under way.
        $maintenances = Maintenance::visible()->with(['components' => $publicComponents, 'series'])->orderBy('starts_at')->orderBy('id')->get();
        $live = $maintenances->filter(fn (Maintenance $m) => $m->starts_at->lte(now()))->values();
        $planned = $maintenances->diff($live)->values();

        // The preview can show the headline in trouble without any: copies, never saved, and
        // only for the headline. The log, the bars and the list keep what really happened.
        $heroOpen = $open;
        $heroLive = $live;
        $heroAll = $all;
        $heroGroups = $groups;
        $heroLoose = $loose;
        if ($sample !== null) {
            $target = $loose->concat($groups->flatMap(fn ($g) => $g->components))->first() ?? $all->first();
            $status = $sample === 'incident' ? ComponentStatus::PartialOutage : ComponentStatus::UnderMaintenance;
            $heroAll = PreviewSample::components($all, $target?->id, $status);
            $heroGroups = PreviewSample::groups($groups, $target?->id, $status);
            $heroLoose = PreviewSample::components($loose, $target?->id, $status);
            if ($sample === 'incident') {
                $heroOpen = collect([PreviewSample::incident($now, $target)])->concat($open);
            } else {
                $heroLive = collect([PreviewSample::maintenance($now, $target)])->concat($live);
            }
        }

        $worst = ComponentStatus::worst($heroAll->pluck('status'));
        $last = $modules['page.show_incidents']
            ? Incident::public()->whereNotNull('resolved_at')->with(['components' => $publicComponents])->latest('resolved_at')->first()
            : null;
        $incidentDays = $modules['page.show_incidents'] ? $this->incidentDays($days, $modules, $page) : [];
        // A quiet span says so once, in the head of the log, instead of a row per empty day.
        $quiet = $page === 1 && $modules['page.show_incidents'] && $open->isEmpty()
            && collect($incidentDays)->every(fn (Collection $day) => $day->isEmpty());

        $overallBar = StatusTimeline::overall($bars);
        // Every public incident that ran on a day of the chart, also one that began before it.
        $windowIncidents = $modules['page.show_incidents']
            ? Incident::public()->with(['components' => $publicComponents])
                ->where(fn ($q) => $q->whereNull('resolved_at')
                    ->orWhere('resolved_at', '>=', Carbon::today()->subDays(Uptime::WINDOW_DAYS - 1)))
                ->get()
            : collect();

        $past = fn () => Incident::public()->whereNotNull('resolved_at');

        return view('status', [
            'groups' => $modules['page.show_services'] ? $groups : collect(),
            'loose' => $modules['page.show_services'] ? $loose : collect(),
            'bars' => $bars,
            'percentages' => $percentages,
            'overall' => $overall,
            'overallBar' => $overallBar,
            'dayNotes' => StatusTimeline::dayNotes($overallBar, $windowIncidents, $now, $bars, $all->pluck('name', 'id')->all()),
            'worst' => $worst,
            'now' => $now,
            'hero' => StatusTimeline::hero(
                $worst, $heroOpen, $heroLive, $last,
                $heroAll->reject(fn (Component $c) => $c->status === ComponentStatus::Operational)->pluck('id'),
                $now,
            ),
            ...$this->heroScene($heroStyle, $modules, $now, $heroOpen, $heroLive, $planned->first(), $heroGroups, $heroLoose),
            'live' => $live,
            'planned' => $planned,
            'ongoing' => $page === 1 ? $open : collect(),
            // Pinned and over: on the first page only, and not a second time when the
            // days of that page already show it. An open one leads under Ongoing anyway.
            'pinned' => $page === 1 && $modules['page.show_incidents']
                ? $past()->where('pinned', true)->whereNotIn('id', collect($incidentDays)->flatten()->whereInstanceOf(Incident::class)->pluck('id'))
                    ->with(['updates', 'components' => $publicComponents])->latest('occurred_at')->limit(self::MAX_PINNED)->get()
                : collect(),
            'days' => $incidentDays,
            // What the log shows, so an older page and a week with a clock change name the right offset.
            'timesIn' => Clock::offsetLabelBetween(
                Carbon::parse(array_key_last($incidentDays) ?? $now->format('Y-m-d'), Clock::timezone()),
                $page === 1 ? $now : Carbon::parse(array_key_first($incidentDays) ?? $now->format('Y-m-d'), Clock::timezone())->endOfDay(),
            ),
            'quiet' => $quiet,
            'quietDays' => max($days, $last?->resolved_at ? (int) $last->resolved_at->startOfDay()->diffInDays(Carbon::today(Clock::timezone())) : 0),
            'description' => $modules['page.show_services']
                ? $this->description($groups->filter(fn (ComponentGroup $g) => $g->components->isNotEmpty())->pluck('name')->merge($loose->pluck('name')))
                : $this->description(collect()),
            'page' => $page,
            // The nearest pages of the log that hold an incident, on either side of this
            // one. The links go straight there: with a few days per page, walking back one
            // page at a time meant clicking through weeks in which nothing happened.
            'olderPage' => $chrome && $modules['page.show_incidents']
                ? $this->pageOf($past()->where('occurred_at', '<', $this->windowStart($days, $page))->latest('occurred_at')->first(), $days)
                : null,
            'newerPage' => $page > 1
                ? min($page - 1, $this->pageOf($past()->where('occurred_at', '>=', $this->windowStart($days, $page)->addDays($days))->oldest('occurred_at')->first(), $days) ?? 1)
                : null,
            'modules' => $modules,
            'theme' => $theme,
            'chrome' => $chrome,
        ]);
    }

    /**
     * The style of the headline and what it draws, or the classic headline when the style has
     * nothing to draw from: Horizon without a measured response time, Core without a service.
     * With the services list switched off the page names no service: Core, which is the list of
     * services, falls back to the classic headline, and Horizon draws its line without the name.
     *
     * @return array{heroStyle: string, heroScene: ?array}
     */
    protected function heroScene(string $style, array $modules, Carbon $now, Collection $open, Collection $live, ?Maintenance $next, Collection $groups, Collection $loose): array
    {
        $named = $modules['page.show_services'];
        $scene = match ($style) {
            HeroStyle::LINE => LineScene::build($now, $this->recentIncidents($modules, $now)->concat($open->whereNull('id')), $open->first(), $live, $next),
            HeroStyle::HORIZON => ($source = HorizonScene::source($loose, $groups))
                ? ['named' => $named] + app(HorizonScene::class)->build($source, $now, $open->first(), $live)
                : null,
            HeroStyle::CORE => $named && ($core = CoreScene::build($groups, $loose, $open, $live, $next, $now))['nodes'] !== [] ? $core : null,
            default => null,
        };

        return ['heroStyle' => $scene === null ? HeroStyle::CLASSIC : $style, 'heroScene' => $scene];
    }

    /** Public incidents that ran in the hours the Line headline covers, open or over. */
    protected function recentIncidents(array $modules, Carbon $now): Collection
    {
        if (! $modules['page.show_incidents']) {
            return collect();
        }

        return Incident::public()
            ->with(['components' => fn ($q) => $q->whereIn('components.id', PublicComponents::query()->select('id'))])
            // Storage is UTC and a Carbon binds in its own zone: compare in UTC, $now is for display.
            ->where('occurred_at', '<=', $now->copy()->utc())
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', $now->copy()->utc()->subHours(LineScene::HOURS)))
            ->get();
    }

    /** What a search result or a link preview says under the title: the services this page watches. */
    protected function description(Collection $names): string
    {
        $names = $names->filter()->unique()->values();
        $text = __('Live status of :services.', ['services' => $names->isEmpty() ? $this->branding->name() : $names->join(', ', __(' and '))]);

        return Str::limit($text, 155, '…');
    }

    /**
     * Midnight, in the customer's zone, of the oldest day on the given page.
     * Page 1 covers today and the span-1 days before it; page 2 the span before that.
     */
    /** The page of the log whose span of days holds this incident; null without one. */
    protected function pageOf(?Incident $incident, int $span): ?int
    {
        if (! $incident) {
            return null;
        }

        $daysAgo = (int) $incident->occurred_at->copy()->startOfDay()->diffInDays(Carbon::today(Clock::timezone()));

        return min(self::MAX_PAGE, intdiv(max(0, $daysAgo), $span) + 1);
    }

    protected function windowStart(int $span, int $page): Carbon
    {
        return Carbon::today(Clock::timezone())->subDays($span * $page - 1);
    }

    /**
     * The days of the log, newest first: what is over, incidents and planned work
     * together, each on the day it began.
     *
     * @return array<string, Collection<int, Incident|Maintenance>>
     */
    protected function incidentDays(int $span, array $modules, int $page = 1): array
    {
        $start = $this->windowStart($span, $page);
        $offset = $span * ($page - 1);
        $publicComponents = fn ($q) => $q->whereIn('components.id', PublicComponents::query()->select('id'));

        $incidents = Incident::public()
            ->with(['updates', 'components' => $publicComponents])
            ->whereNotNull('resolved_at')
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $start->copy()->addDays($span))
            ->get();

        // Finished maintenance stays on its day, so a day of planned work no longer reads
        // "No incidents" once it is over. Cancelled work never happened. Bounds in UTC,
        // as stored; the day it lands on is read in the customer's zone below.
        $maintenances = Maintenance::completed()
            ->with(['components' => $publicComponents])
            ->where('starts_at', '>=', $start->copy()->utc())
            ->where('starts_at', '<', $start->copy()->addDays($span)->utc())
            ->get();

        $entries = collect($incidents->all())->concat($maintenances->all())
            ->sortByDesc(fn (Incident|Maintenance $e) => self::began($e)->getTimestamp())
            ->groupBy(fn (Incident|Maintenance $e) => self::began($e)->format('Y-m-d'));

        $days = [];
        for ($i = $offset; $i < $offset + $span; $i++) {
            // Days are the customer's days: occurred_at is read in their zone above.
            $key = Carbon::today(Clock::timezone())->subDays($i)->format('Y-m-d');
            $day = $entries->get($key, collect())->values();

            // With empty days switched off, a quiet week collapses instead of
            // filling the page with "No incidents".
            if ($day->isEmpty() && ! $modules['page.show_empty_days']) {
                continue;
            }

            $days[$key] = $day;
        }

        return $days;
    }

    /** Where an entry of the log sits: when the incident began, or the work started. */
    private static function began(Incident|Maintenance $entry): CarbonInterface
    {
        return $entry instanceof Maintenance ? $entry->starts_at : $entry->occurred_at;
    }
}
