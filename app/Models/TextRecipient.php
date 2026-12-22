<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStatusPage;
use App\Services\PublicComponents;
use App\Services\TextChannel;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Someone who gets a text about incidents: added by an administrator (with a
 * name and a group), or signed up on the status page (with neither). Not
 * Auditable, like Subscriber: the controllers record what was done, by name.
 *
 * @property int $id
 * @property int $status_page_id
 * @property int|null $text_group_id
 * @property int|null $component_group_id
 * @property string|null $name
 * @property string $phone
 * @property string $last4
 * @property bool $enabled
 * @property bool $all_services
 */
class TextRecipient extends Model
{
    use BelongsToStatusPage;

    protected $guarded = [];

    protected $hidden = ['phone', 'phone_key'];

    protected $attributes = ['enabled' => true, 'all_services' => true];

    protected $casts = [
        'phone' => 'encrypted',
        'enabled' => 'boolean',
        'all_services' => 'boolean',
        'stopped_at' => 'datetime',
    ];

    /** @return BelongsTo<TextGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(TextGroup::class, 'text_group_id');
    }

    /** @return BelongsToMany<Component, $this> */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Component::class);
    }

    /** Added by an administrator, not signed up on the page. */
    public function isChosen(): bool
    {
        return $this->text_group_id !== null;
    }

    public function isStopped(): bool
    {
        return $this->stopped_at !== null;
    }

    /** Ticked on the list. Someone who answered STOP never is, whatever was chosen for them. */
    public function getsTexts(): bool
    {
        return $this->enabled && ! $this->isStopped();
    }

    /**
     * How the screens and the audit log name them: never more of the number than four digits.
     *
     * @return Attribute<string, never>
     */
    protected function label(): Attribute
    {
        return Attribute::get(fn () => $this->name ?? $this->masked());
    }

    public function masked(): string
    {
        return PhoneNumber::mask($this->last4);
    }

    /**
     * Who is ticked, and so gets the next text: the number on the screens. Sign ups
     * count only while everyone may sign up.
     *
     * @return Builder<TextRecipient>
     */
    public static function receiving(): Builder
    {
        return self::query()->where('enabled', true)->whereNull('stopped_at')
            ->when(! TextChannel::everyone(), fn (Builder $q) => $q->whereNotNull('text_group_id'));
    }

    /**
     * People whose choice of services takes in this incident. Only components the
     * public page shows count; an incident without any is about everything.
     *
     * @param  Builder<TextRecipient>  $query
     */
    public function scopeAbout(Builder $query, Incident $incident): void
    {
        $ids = $incident->components()->pluck('components.id');
        if ($ids->isEmpty()) {
            return;
        }

        $shown = PublicComponents::query()->whereKey($ids)->pluck('component_group_id', 'id');
        $query->where(fn (Builder $q) => $q->where('all_services', true)
            ->orWhereIn('component_group_id', $shown->filter()->unique()->values())
            ->orWhereHas('components', fn (Builder $c) => $c->whereIn('components.id', $shown->keys())));
    }
}
