<?php

namespace App\Models;

use App\Casts\LocalTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line in the audit trail. Append-only by intent: nothing in the
 * application updates or deletes a row, apart from pruning by age.
 */
class AuditEntry extends Model
{
    protected $table = 'audit_log';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['changes' => 'array', 'created_at' => LocalTime::class];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<StatusPage, $this> */
    public function statusPage(): BelongsTo
    {
        return $this->belongsTo(StatusPage::class);
    }

    /**
     * One line per change. A change is either {from, to} or a plain value
     * (a backup's name, a template key); the plain kind used to render as "— → —".
     *
     * @return list<array{field: string, from: ?string, to: ?string, plain: bool}>
     */
    public function changeLines(): array
    {
        $lines = [];
        // $this->changes would hit Eloquent's own dirty-tracking property, not the column.
        foreach ((array) ($this->getAttribute('changes') ?: []) as $field => $change) {
            $label = ucfirst(str_replace('_', ' ', (string) $field));
            $lines[] = is_array($change)
                ? ['field' => $label, 'from' => self::text($change['from'] ?? null, (string) $field), 'to' => self::text($change['to'] ?? null, (string) $field), 'plain' => false]
                : ['field' => $label, 'from' => null, 'to' => (string) $change, 'plain' => true];
        }

        return $lines;
    }

    /** The subject as shown: a setting is stored under its key, "update.keep_backups" reads "Update: keep backups". */
    public function subjectText(): ?string
    {
        $label = $this->subject_label;

        return $label !== null && in_array($this->subject_type, ['Setting', 'StatusPageSetting'], true)
            ? self::words(str_replace('.', ': ', $label))
            : $label;
    }

    /**
     * One side of a change as text. Page access stores a list per side
     * (page id => role); printed as is, that stops the page and the download.
     */
    public static function text(mixed $value, string $field = ''): ?string
    {
        if (! is_array($value)) {
            return $value === null ? null : (string) $value;
        }
        if ($value === []) {
            return null;
        }
        if ($field === 'pages' && ! array_is_list($value)) {
            // Page access is stored as page id => role: read it as "Harbor: Read only".
            $names = StatusPage::query()->whereKey(array_keys($value))->pluck('name', 'id');
            $roles = ['viewer' => 'Read only', 'editor' => 'Editor', 'admin' => 'Page admin'];

            return collect($value)->map(fn ($role, $id) => ($names[$id] ?? '#'.$id).': '.__($roles[$role] ?? (string) $role))->implode(', ');
        }

        return collect($value)
            ->map(fn ($item, $key) => (array_is_list($value) ? '' : $key.': ').(is_scalar($item) ? (string) $item : json_encode($item)))
            ->implode(', ');
    }

    /** "component.created" reads as "Component created" in a table, in the admin's language. */
    public function actionLabel(): string
    {
        [$subject, $verb] = array_pad(explode('.', $this->action, 2), 2, '');

        return __(self::words($subject).' '.str_replace(['2fa', '_'], ['two factor', ' '], $verb));
    }

    /** "api_token" as "API token", "2fa" as "Two factor". */
    public static function words(string $name): string
    {
        return preg_replace(['/^Api\b/', '/^Sso\b/', '/^2fa\b/'], ['API', 'SSO', 'Two factor'], ucfirst(str_replace('_', ' ', $name)));
    }
}
