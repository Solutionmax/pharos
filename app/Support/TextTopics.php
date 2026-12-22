<?php

namespace App\Support;

use App\Models\ComponentGroup;
use App\Models\TextRecipient;
use App\Services\PublicComponents;

/**
 * What an administrator can pick under "Texts about": everything, one service,
 * or a component that belongs to none. Only what the public page shows.
 */
final class TextTopics
{
    public const ALL = 'all';

    /** Leaves a choice the select cannot show, such as several services from the sign up form, as it is. */
    public const KEEP = 'keep';

    /** @return array<string, string> value => label */
    public static function options(): array
    {
        $options = [self::ALL => __('All services')];
        foreach (PublicComponents::query()->whereNull('component_group_id')->orderBy('position')->orderBy('id')->pluck('name', 'id') as $id => $name) {
            $options["component:$id"] = $name;
        }
        foreach (ComponentGroup::query()->where('visible', true)->orderBy('position')->orderBy('id')->pluck('name', 'id') as $id => $name) {
            $options["service:$id"] = $name;
        }

        return $options;
    }

    /** The option a person has now; "keep" when none of them says it. */
    public static function of(?TextRecipient $person): string
    {
        if ($person === null || $person->all_services) {
            return self::ALL;
        }
        $components = $person->components()->pluck('components.id');
        $value = match (true) {
            $person->component_group_id !== null => "service:{$person->component_group_id}",
            $components->count() === 1 => 'component:'.$components->first(),
            default => self::KEEP,
        };

        return isset(self::options()[$value]) ? $value : self::KEEP;
    }

    public static function has(string $value): bool
    {
        return $value === self::KEEP || isset(self::options()[$value]);
    }

    public static function store(TextRecipient $person, string $value): void
    {
        if ($value === self::KEEP) {
            return;
        }
        [$kind, $id] = array_pad(explode(':', $value, 2), 2, null);
        $person->forceFill(['all_services' => $kind === self::ALL, 'component_group_id' => $kind === 'service' ? (int) $id : null])->save();
        $person->components()->sync($kind === 'component' ? [(int) $id] : []);
    }
}
