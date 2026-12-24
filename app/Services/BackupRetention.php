<?php

namespace App\Services;

use App\Models\BackupDestination;
use App\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;

/**
 * Which backups at a destination are past their term. Only names Pharos gives count, the
 * newest always stay however old they are, and a file that may belong to another
 * installation is left alone unless somebody said that the older ones may go too.
 */
final class BackupRetention
{
    /** The terms on the screen, in days; 0 keeps everything. */
    public const DAYS = [7, 14, 30, 90, 0];

    public const ADVISED = 30;

    /** These stay, so a month of failed backups does not end with an empty destination. */
    public const NEWEST = 7;

    /** The rest goes after the next backup: removing is not worth a long wait. */
    private const AT_ONCE = 200;

    /**
     * @param  list<string>  $names  the backups at the destination
     * @return list<string> oldest first
     */
    public static function expired(BackupDestination $destination, array $names): array
    {
        $made = self::ours($destination, $names);

        return array_slice(array_reverse(self::past($made, (int) $destination->keep_days)), 0, self::AT_ONCE);
    }

    /**
     * The backups the term of this destination is about, whatever their age.
     *
     * @param  list<string>  $names
     * @return array<string, int> name => when it was made
     */
    private static function ours(BackupDestination $destination, array $names): array
    {
        if (! $destination->keep_days || $destination->keep_since === null) {
            return [];
        }
        $since = $destination->keep_since->getTimestamp();
        $ours = $destination->runs()->whereNotNull('file')->pluck('file')->flip();
        // Another destination can point at the same folder; what is on record there is not ours to remove.
        $theirs = BackupRun::where('backup_destination_id', '!=', $destination->getKey())->whereNotNull('file')->pluck('file')->flip();
        $made = [];
        foreach ($names as $name) {
            $at = self::madeAt($name);
            if ($at !== null && ($at < $since ? $destination->keep_older && ! $theirs->has($name) : $ours->has($name))) {
                $made[$name] = $at;
            }
        }

        return $made;
    }

    /** How many of the backups made at these times go with the next one, which is the newest by then. @param list<int> $dates */
    public static function count(array $dates, int $days): int
    {
        return $days === 0 ? 0 : count(self::past([...$dates, now()->getTimestamp()], $days));
    }

    /** The line on the card: what goes and when, with the choice that is set now. */
    public static function plan(BackupDestination $destination): HtmlString
    {
        $days = (int) $destination->keep_days;
        $files = $destination->stored_files;
        if ($days === 0 || $files === null) {
            return new HtmlString($days === 0 ? __('Pharos removes nothing here.') : __('Backups older than :days days go after the next backup.', ['days' => $days]));
        }
        $ours = self::ours($destination, array_keys($files));
        $going = self::count(array_values($ours), $days);
        $stay = count(array_filter(array_keys(array_diff_key($files, $ours)), fn (string $name) => (self::madeAt($name) ?? PHP_INT_MAX) < $destination->keep_since?->getTimestamp()));
        $day = fn (int $at) => CarbonImmutable::createFromTimestamp($at, Clock::timezone())->translatedFormat('D j M');
        // Past its term and still not going: it is one of the newest.
        $first = $ours === [] ? null : min($ours) + $days * 86400;
        $ahead = $first !== null && $first > now()->getTimestamp();
        $text = match (true) {
            $going > 0 => trans_choice(':n of the :total is older than :days days and goes after the next backup.|:n of the :total are older than :days days and go after the next backup.', $going, ['n' => "<b>$going</b>", 'total' => count($files), 'days' => $days])
                .($going > self::AT_ONCE ? ' '.__('At most :n go at a time, the rest with the backups after that.', ['n' => self::AT_ONCE]) : ''),
            $stay > 0 && $ahead => __('Newer ones go after :days days, the first after :date at the earliest.', ['days' => $days, 'date' => $day($first)]),
            $stay > 0 => __('Newer ones go after :days days.', ['days' => $days]),
            $ahead => __('Nothing to remove yet. The oldest is from :from and goes after :date.', ['from' => '<b>'.$day(min($ours)).'</b>', 'date' => $day($first)]),
            $ours !== [] => __('Nothing to remove yet. The :newest newest always stay, however old they are.', ['newest' => self::NEWEST]),
            default => __('Backups older than :days days go after the next backup.', ['days' => $days]),
        };
        $before = $stay ? trans_choice('The backup that was there already stays.|The :n backups that were there already stay.', $stay, ['n' => "<b>$stay</b>"]).' ' : '';

        return new HtmlString($before.StatusTimeline::sentence($text));
    }

    /** The moment in a name such as pharos-20261224-024500-0123456789abcdef.zip, which is UTC. */
    public static function madeAt(string $name): ?int
    {
        $at = \DateTimeImmutable::createFromFormat('!Ymd-His', substr($name, 7, 15), new \DateTimeZone('UTC'));

        return $at === false ? null : $at->getTimestamp();
    }

    /** @param array<array-key, int> $made @return list<array-key> newest first */
    private static function past(array $made, int $days): array
    {
        arsort($made);
        $limit = now()->subDays($days)->getTimestamp();

        return array_keys(array_filter(array_slice($made, self::NEWEST, null, true), fn (int $at) => $at < $limit));
    }

    public static function label(int $days): string
    {
        return $days === 0 ? __('Everything') : __(':n days', ['n' => $days]);
    }

    /**
     * What the screen says with each choice.
     *
     * @return list<array{days: int, label: string, text: string, now: string}>
     */
    public static function choices(BackupDestination $destination): array
    {
        $dates = $destination->stored_files === null ? null : array_values(array_filter(array_map(self::madeAt(...), array_keys($destination->stored_files))));

        return array_map(function (int $days) use ($dates): array {
            $fill = ['days' => $days, 'n' => $days ? self::count($dates ?? [], $days) : 0, 'total' => count($dates ?? []), 'newest' => self::NEWEST];

            return [
                'days' => $days,
                'label' => self::label($days),
                'text' => $days === 0
                    ? __('Pharos removes nothing. The storage fills up until you clean it up at the destination yourself.')
                    : __('After every backup that has arrived and was checked, Pharos removes its own backups older than :days days. The :newest newest always stay, however old they are.', $fill),
                'now' => match (true) {
                    ! $dates || $days === 0 => '',
                    $fill['n'] === 0 => __('None of the :total there is older than :days days yet. They go once they are.', $fill),
                    default => __('Older than :days days now: :n of the :total there. They go after the next backup.', $fill),
                },
            ];
        }, self::DAYS);
    }
}
