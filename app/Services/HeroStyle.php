<?php

namespace App\Services;

use App\Models\Setting;

/**
 * How the headline of a status page looks: the classic sentence, or one of three styles that
 * show a little of what lies behind it. Each status page has its own (Appearance › Layout).
 */
final class HeroStyle
{
    public const KEY = 'page.hero';

    public const CLASSIC = 'classic';

    public const LINE = 'line';

    public const HORIZON = 'horizon';

    public const CORE = 'core';

    /** In the order of the Layout screen. 'needs' is shown under a style that needs data the page may lack. */
    public const STYLES = [
        self::CLASSIC => ['label' => 'Classic', 'help' => 'The headline and one line of facts.'],
        self::LINE => ['label' => 'Line', 'help' => 'The past 12 hours as one line, with what is planned after now.'],
        self::HORIZON => ['label' => 'Horizon', 'help' => 'Response time of the past 24 hours under the headline.', 'needs' => 'Needs response time on a service'],
        self::CORE => ['label' => 'Core', 'help' => 'Every service on its own line from the status.'],
    ];

    /** What the preview of the Layout screen can pretend is going on, beside what really is. */
    public const SAMPLES = ['incident', 'maintenance'];

    public static function valid(mixed $style): string
    {
        return is_string($style) && isset(self::STYLES[$style]) ? $style : self::CLASSIC;
    }

    public static function current(): string
    {
        return self::valid(Setting::get(self::KEY, self::CLASSIC));
    }
}
