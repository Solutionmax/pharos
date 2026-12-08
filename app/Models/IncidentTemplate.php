<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToStatusPage;
use Illuminate\Database\Eloquent\Model;

class IncidentTemplate extends Model
{
    use Auditable, BelongsToStatusPage;

    protected $auditName = 'incident_template';

    protected $guarded = [];

    /** A {{name}} placeholder, with or without spaces inside the braces. */
    public const PLACEHOLDER = '/\{\{\s*([a-z_]+)\s*\}\}/i';

    /** Replaces {{name}} placeholders. Unknown placeholders are left alone, never blanked. */
    public function render(string $field, array $vars): string
    {
        return preg_replace_callback(
            self::PLACEHOLDER,
            fn ($m) => $vars[$m[1]] ?? $m[0],
            (string) $this->{$field},
        );
    }

    /**
     * The placeholders still in a text, each once, in the order they appear. Left in,
     * they were published and mailed as they stand ("SMTP is down for {{ who }}").
     *
     * @return list<string>
     */
    public static function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $matches);

        return array_values(array_unique($matches[1]));
    }
}
