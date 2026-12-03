<?php

namespace App\Support;

/**
 * A span of seconds the way a person says it. A month of uptime is 2,592,000
 * seconds; nobody reads that. The exact figure belongs beside it (a title, the
 * CSV), not in it.
 */
final class Duration
{
    /**
     * "0", "< 1 min", "34 min", "1 h 27 min", "3 d", "2 d 3 h". Rounded to the
     * minute; once there are days the minutes are left out.
     */
    public static function human(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0';
        }
        if ($seconds < 60) {
            return __('< 1 min');
        }
        $minutes = (int) round($seconds / 60);
        [$days, $hours, $rest] = [intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60];
        $parts = match (true) {
            $days > 0 => [__(':n d', ['n' => $days]), $hours > 0 ? __(':n h', ['n' => $hours]) : null],
            $hours > 0 => [__(':n h', ['n' => $hours]), $rest > 0 ? __(':n min', ['n' => $rest]) : null],
            default => [__(':n min', ['n' => $rest])],
        };

        return implode(' ', array_filter($parts));
    }
}
