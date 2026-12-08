<?php

namespace App\Rules;

use App\Models\IncidentTemplate;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Text that a template filled in, with nothing left to fill. Report an incident
 * puts a template's {{placeholders}} in the title and message; one left in was
 * published and mailed as it stood.
 */
class NoTemplatePlaceholders implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $left = is_string($value) ? IncidentTemplate::placeholders($value) : [];

        if ($left !== []) {
            $fail(__('Fill in what the template left open before publishing: :names.', [
                'names' => implode(', ', array_map(fn (string $name) => '{{ '.$name.' }}', $left)),
            ]));
        }
    }
}
