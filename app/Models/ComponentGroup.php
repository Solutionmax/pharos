<?php

namespace App\Models;

use App\Enums\ComponentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToStatusPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ComponentGroup extends Model
{
    use Auditable, BelongsToStatusPage;

    protected $guarded = [];

    protected $attributes = ['collapsed' => true, 'visible' => true, 'position' => 0];

    protected $casts = ['collapsed' => 'boolean', 'visible' => 'boolean'];

    protected static function booted(): void
    {
        // Its components stay, and so do the texts about them. Whoever is left without any gets all of them.
        static::deleting(function (self $group) {
            $components = $group->components()->pluck('id');
            foreach (TextRecipient::where('component_group_id', $group->id)->get() as $person) {
                $person->components()->syncWithoutDetaching($components);
                $person->forceFill(['component_group_id' => null, 'all_services' => $components->isEmpty()])->save();
            }
            $group->components()->update(['component_group_id' => null]);
        });
    }

    /** @return HasMany<Component, $this> */
    public function components(): HasMany
    {
        return $this->hasMany(Component::class)->orderBy('position');
    }

    /** A group is only as healthy as its worst member. */
    public function status(): ComponentStatus
    {
        // Compare the enum values, not the enum objects — objects have no order.
        $worst = $this->components->where('enabled', true)->max(fn ($c) => $c->status->value) ?? 1;

        return ComponentStatus::from((int) $worst);
    }
}
