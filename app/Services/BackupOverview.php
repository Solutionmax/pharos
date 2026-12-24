<?php

namespace App\Services;

use App\Console\Commands\RunRemoteBackups;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Support\Bytes;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** What the card of one backup destination shows: now, the last nights and the list. */
class BackupOverview
{
    public const NIGHTS = 30;

    /** Nights named in the sentence before it says "and more" by leaving them to the strip. */
    private const NAMED = 3;

    /** The nightly backup may start this much late before its night counts as missed. */
    private const GRACE_MINUTES = 15;

    /**
     * @param  bool  $fresh  the answer to Back up now: a good result is shown once, a failure stays
     * @return array{current: ?BackupRun, panel: ?BackupRun, runs: Collection<int, BackupRun>, rows: list<array{at: int, bytes: ?int, run: ?BackupRun}>, before: string, failed: int, last: array{tone: string, text: string}, stored: ?int, storedBytes: string, never: bool, next: string, nights: list<array{tone: string, text: string}>, sentence: string, error: ?string, notRemoved: int}
     */
    public static function of(BackupDestination $destination, bool $fresh = false): array
    {
        $all = $destination->runs()->where('started_at', '>=', now()->subDays(BackupRun::KEEP_DAYS))->orderByDesc('started_at')->orderByDesc('id')->get();
        $current = $all->first(fn (BackupRun $run) => $run->isRunning());
        $runs = $all->reject(fn (BackupRun $run) => $run->isRunning())->values();
        $latest = $runs->first();
        $failed = $latest !== null && ! $latest->arrived();
        // The panel names the reason of a failed run; this is for what is not a run, such as "another backup is running".
        $error = $destination->last_error;
        if ($current !== null || ($failed && $error !== null && str_ends_with($error, (string) $latest->error))) {
            $error = null;
        }
        $next = self::next();
        [$nights, $sentence] = self::nights($runs, $next->subDay());
        $never = $runs->isEmpty() && $destination->last_success_at === null;
        $rows = self::rows($destination, $all, $runs);

        return [
            'current' => $current,
            'panel' => $current ?? ($failed || ($fresh && $error === null) ? $latest : null),
            'runs' => $runs,
            'rows' => $rows,
            'before' => self::before($destination, $rows),
            'failed' => $runs->reject(fn (BackupRun $run) => $run->arrived())->count(),
            'last' => self::last($destination, $current, $latest),
            'stored' => $destination->stored_count ?? ($never ? 0 : null),
            'storedBytes' => Bytes::human((int) $destination->stored_bytes),
            'never' => $never,
            'next' => self::nextLabel($next),
            'nights' => $nights,
            'sentence' => $sentence ?? ($never ? __('Nothing has gone to this destination yet. Wait for the next backup, or start one now.') : __('Every night shows up here from now on.')),
            'error' => $error,
            // The last backup that arrived says how the cleaning up went; it stays until the next one.
            'notRemoved' => $latest?->arrived() ? $latest->not_removed : 0,
        ];
    }

    /**
     * The history: the runs, and the backups at the destination that no run is on record for.
     * Those are from before the record, or another Pharos made them.
     *
     * ponytail: every backup is a row; with thousands of them at one destination this needs pages.
     *
     * @param  Collection<int, BackupRun>  $all  also the one that runs now
     * @param  Collection<int, BackupRun>  $runs  newest first
     * @return list<array{at: int, bytes: ?int, run: ?BackupRun}> newest first
     */
    private static function rows(BackupDestination $destination, Collection $all, Collection $runs): array
    {
        $rows = [];
        foreach ($runs as $run) {
            $rows[] = ['at' => $run->started_at->getTimestamp(), 'bytes' => $run->arrived() ? (int) $run->bytes_total : null, 'run' => $run];
        }
        $files = array_filter(array_map(BackupRetention::madeAt(...), array_combine($names = array_keys($destination->stored_files ?? []), $names)));
        $files = array_diff_key($files, $all->pluck('file')->filter()->flip()->all());
        // A run that failed after the upload did not write down a name, but its file lies there: made in that time, so the same backup.
        foreach ($all->whereNull('file')->whereIn('step', ['upload', 'check']) as $run) {
            $from = $run->started_at->getTimestamp();
            $to = $run->finished_at?->getTimestamp() ?? $from + BackupRun::MAX_SECONDS;
            unset($files[array_key_first(array_filter($files, fn (int $at) => $at >= $from && $at <= $to)) ?? '']);
        }
        foreach ($files as $name => $at) {
            $rows[] = ['at' => $at, 'bytes' => (int) $destination->stored_files[$name], 'run' => null];
        }
        usort($rows, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return $rows;
    }

    /** Why some rows have only a date and a size. @param list<array{at: int, bytes: ?int, run: ?BackupRun}> $rows */
    private static function before(BackupDestination $destination, array $rows): string
    {
        $first = collect($rows)->last(fn (array $row) => $row['run'] !== null);
        $older = array_filter($rows, fn (array $row) => $row['run'] === null);
        $n = count($older);

        return match (true) {
            $n === 0 => '',
            $first !== null && max(array_column($older, 'at')) < $first['at'] && $destination->runs()->where('started_at', '<', now()->subDays(BackupRun::KEEP_DAYS))->doesntExist() => StatusTimeline::sentence(trans_choice('Pharos keeps a record since :day. Of the backup from before that it only knows the date and the size.|Pharos keeps a record since :day. Of the :n backups from before that it only knows the date and the size.', $n, ['day' => self::day(CarbonImmutable::createFromTimestamp($first['at'], Clock::timezone())), 'n' => $n])),
            default => __('Of some backups Pharos only knows the date and the size: another Pharos made them, or they are older than its record.'),
        };
    }

    private static function next(): CarbonImmutable
    {
        $next = CarbonImmutable::now('UTC')->setTimeFromTimeString(RunRemoteBackups::DAILY_AT);

        return ($next->isPast() ? $next->addDay() : $next)->setTimezone(Clock::timezone());
    }

    private static function nextLabel(CarbonImmutable $next): string
    {
        $time = ['time' => $next->format('H:i')];

        return match (true) {
            $next->hour < 6 => __('Tonight at :time', $time),
            $next->isSameDay(Clock::now()) => __('Today at :time', $time),
            default => __('Tomorrow at :time', $time),
        };
    }

    /** @return array{tone: string, text: string} */
    private static function last(BackupDestination $destination, ?BackupRun $current, ?BackupRun $latest): array
    {
        if ($current) {
            return ['tone' => 'run', 'text' => __('Backing up')];
        }
        if ($latest !== null && $latest->finished_at === null) {
            return ['tone' => 'bad', 'text' => __('No result recorded')];
        }
        // Without a run on record: a failure from before the update. A backup that had to wait for another did not fail.
        $failed = $latest !== null ? ! $latest->arrived() : $destination->last_error !== null && $destination->last_attempt_at?->gt($destination->last_success_at ?? '1970-01-01');
        if ($failed) {
            return ['tone' => 'bad', 'text' => __('Last backup failed')];
        }
        if ($destination->last_success_at === null) {
            return ['tone' => '', 'text' => __('No backup yet')];
        }
        $at = $destination->last_success_at->copy()->setTimezone(Clock::timezone());
        $now = Clock::now();

        return ['tone' => 'ok', 'text' => match (true) {
            $at->isSameDay($now) => __('Last backup today at :time', ['time' => $at->format('H:i')]),
            $at->isSameDay($now->copy()->subDay()) => __('Last backup yesterday at :time', ['time' => $at->format('H:i')]),
            default => __('Last backup :date', ['date' => $at->translatedFormat('D j M, H:i')]),
        }];
    }

    /**
     * One entry per night, oldest first, and the sentence under them. Null for the
     * sentence as long as no nightly backup is on record.
     *
     * @param  Collection<int, BackupRun>  $runs  newest first
     * @return array{list<array{tone: string, text: string}>, ?string}
     */
    private static function nights(Collection $runs, CarbonImmutable $last): array
    {
        // A night goes by the date of the schedule, so a run that had to wait its turn stays with its own night.
        $nightly = $runs->filter(fn (BackupRun $run) => $run->nightly && $run->finished_at !== null)->groupBy(fn (BackupRun $run) => $run->started_at->utc()->toDateString());
        $byHand = $runs->where('nightly', false)->groupBy(fn (BackupRun $run) => $run->started_at->toDateString());
        $zone = $last->getTimezone();
        $last = $last->utc();
        if ($last->diffInMinutes(now(), true) < self::GRACE_MINUTES && ! $nightly->has($last->toDateString())) {
            $last = $last->subDay();
        }
        $first = $nightly->keys()->last();
        $nights = $failed = $missed = [];
        $counted = 0;
        for ($i = self::NIGHTS - 1; $i >= 0; $i--) {
            $date = $last->subDays($i);
            $local = $date->setTimezone($zone);
            $day = self::day($local);
            $run = $nightly->get($date->toDateString())?->first();
            $counted += (int) ($first !== null && $date->toDateString() >= $first);
            if ($run === null && $first !== null && $date->toDateString() >= $first) {
                $missed[] = $day;
            } elseif ($run !== null && ! $run->arrived()) {
                $failed[] = $day;
            }
            $text = match (true) {
                $run === null => __(':day: no nightly backup on record.', ['day' => $day]),
                $run->arrived() => __(':day: nightly backup, :size in :time.', ['day' => $day, 'size' => Bytes::human((int) $run->bytes_total), 'time' => $run->took()]),
                default => __(':day: the nightly backup failed.', ['day' => $day]),
            };
            $times = $byHand->get($local->toDateString())?->reverse()->map(fn (BackupRun $r) => $r->started_at->format('H:i'))->implode(', ');
            $nights[] = ['tone' => $run === null ? 'none' : ($run->arrived() ? 'ok' : 'bad'), 'text' => StatusTimeline::sentence($text).($times ? ' '.__('By hand: :times.', ['times' => $times]) : '')];
        }
        if ($first === null || $counted === 0) {
            return [$nights, null];
        }
        $arrived = $counted - count($failed) - count($missed);
        $since = self::day($last->subDays($counted - 1)->setTimezone($zone));
        $sentence = match (true) {
            $arrived === self::NIGHTS => __('All of the last :n nights arrived.', ['n' => self::NIGHTS]),
            $arrived === $counted => __('Every night arrived since :day.', ['day' => $since]),
            $arrived === 0 => __('No nightly backup arrived since :day.', ['day' => $since]),
            default => __(':ok of the last :n nights arrived.', ['ok' => $arrived, 'n' => $counted]),
        };
        foreach ($arrived === 0 ? [] : [[$failed, 'Failed: :days.'], [$missed, 'No result: :days.']] as [$days, $label]) {
            if ($days !== [] && count($days) <= self::NAMED) {
                $sentence .= ' '.__($label, ['days' => implode(', ', $days)]);
            }
        }

        return [$nights, StatusTimeline::sentence($sentence)];
    }

    private static function day(CarbonInterface $date): string
    {
        return $date->translatedFormat('D j M');
    }
}
