<?php

namespace App\Enums;

/** Values 1-4 match Cachet 2.x so imported data and existing API clients keep working. */
enum ComponentStatus: int
{
    case Operational = 1;
    case PerformanceIssues = 2;
    case PartialOutage = 3;
    case MajorOutage = 4;
    case UnderMaintenance = 5;

    public function label(): string
    {
        return match ($this) {
            self::Operational => 'Operational',
            self::PerformanceIssues => 'Degraded performance',
            self::PartialOutage => 'Partial outage',
            self::MajorOutage => 'Major outage',
            self::UnderMaintenance => 'Under maintenance',
        };
    }

    /** The word for a machine (/status.json). It never changes, also when the label does. */
    public function key(): string
    {
        return match ($this) {
            self::Operational => 'operational',
            self::PerformanceIssues => 'degraded_performance',
            self::PartialOutage => 'partial_outage',
            self::MajorOutage => 'major_outage',
            self::UnderMaintenance => 'under_maintenance',
        };
    }

    /** CSS modifier used by the status page and the uptime bars. */
    public function tone(): string
    {
        return match ($this) {
            self::Operational => 'ok',
            self::PerformanceIssues => 'w',
            self::PartialOutage => 'p',
            self::MajorOutage => 'b',
            self::UnderMaintenance => 'm',
        };
    }

    /**
     * The worst of several, Operational for none. Never compare the values for this:
     * maintenance is 5 to match Cachet, and planned work must not hide an outage.
     *
     * @param  iterable<self>  $statuses
     */
    public static function worst(iterable $statuses): self
    {
        $mildestFirst = [self::Operational, self::UnderMaintenance, self::PerformanceIssues, self::PartialOutage, self::MajorOutage];
        $worst = 0;
        foreach ($statuses as $status) {
            $worst = max($worst, (int) array_search($status, $mildestFirst, true));
        }

        return $mildestFirst[$worst];
    }

    public function isDown(): bool
    {
        return in_array($this, [self::PartialOutage, self::MajorOutage], true);
    }
}
