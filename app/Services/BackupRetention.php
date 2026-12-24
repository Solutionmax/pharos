<?php

namespace App\Services;

use App\Models\BackupDestination;
use App\Models\BackupRun;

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

        return array_slice(array_reverse(self::past($made, $destination->keep_days)), 0, self::AT_ONCE);
    }

    /** How many of the backups made at these times go with the next one, which is the newest by then. @param list<int> $dates */
    public static function count(array $dates, int $days): int
    {
        return $days === 0 ? 0 : count(self::past([...$dates, now()->getTimestamp()], $days));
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
        $dates = $destination->stored_dates;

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
