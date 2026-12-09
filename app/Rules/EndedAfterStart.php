<?php

namespace App\Rules;

use App\Services\Clock;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * The end of an incident logged after the fact: not before it started, and not
 * ahead of now. Read like StartedAlready: a bare time is the wall time of the zone
 * in effect, which is what a datetime-local input sends.
 */
class EndedAfterStart implements ValidationRule
{
    public function __construct(private mixed $start) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $end = self::parse($value);
        if ($end === null) {
            return; // Empty means now; anything else unreadable is the date rule's to name.
        }
        if ($end->greaterThan(now()->addMinutes(StartedAlready::TOLERANCE_MINUTES))) {
            $fail(__('An incident cannot end in the future.'));

            return;
        }
        $start = self::parse($this->start) ?? now();
        if ($end->lessThan($start)) {
            $fail(__('An incident cannot end before it started.'));
        }
    }

    private static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value, Clock::timezone());
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
