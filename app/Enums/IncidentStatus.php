<?php

namespace App\Enums;

/** Values 1-4 match Cachet 2.x. */
enum IncidentStatus: int
{
    case Investigating = 1;
    case Identified = 2;
    case Watching = 3;
    case Resolved = 4;

    public function label(): string
    {
        return match ($this) {
            self::Investigating => 'Investigating',
            self::Identified => 'Identified',
            self::Watching => 'Monitoring',
            self::Resolved => 'Resolved',
        };
    }

    /** The word for a machine (/status.json). It never changes, also when the label does. */
    public function key(): string
    {
        return match ($this) {
            self::Investigating => 'investigating',
            self::Identified => 'identified',
            self::Watching => 'monitoring',
            self::Resolved => 'resolved',
        };
    }

    public static function fromName(string $name): self
    {
        if (strcasecmp($name, 'Monitoring') === 0) {
            return self::Watching;
        }

        foreach (self::cases() as $case) {
            if (strcasecmp($case->name, $name) === 0) {
                return $case;
            }
        }
        throw new \ValueError("Unknown incident status [{$name}]");
    }
}
