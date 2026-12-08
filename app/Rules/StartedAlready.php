<?php

namespace App\Rules;

use App\Services\Clock;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * The start of an incident: now or earlier. An incident goes live and reaches
 * subscribers the moment it is saved, so one dated ahead was announced at once
 * and the page counted "12 d so far". Work that is still to come is maintenance.
 *
 * Read the way the incident stores it (see LocalTime): a time with an offset
 * keeps it, a bare one is the wall time of the zone in effect.
 */
class StartedAlready implements ValidationRule
{
    /** A clock a little ahead, here or at the caller, is not a plan. */
    public const TOLERANCE_MINUTES = 5;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }
        try {
            $start = Carbon::parse($value, Clock::timezone());
        } catch (InvalidFormatException) {
            return; // The date rule says what is wrong with it.
        }

        if ($start->greaterThan(now()->addMinutes(self::TOLERANCE_MINUTES))) {
            $fail(__('An incident cannot start in the future: it goes live and reaches subscribers at once. For planned work, schedule maintenance instead.'));
        }
    }
}
