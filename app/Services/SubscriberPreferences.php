<?php

namespace App\Services;

use App\Models\Subscriber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SubscriberPreferences
{
    public static function validate(Request $request): array
    {
        return $request->validate([
            'all_services' => ['sometimes', 'boolean'],
            'component_ids' => ['required_if:all_services,0,false', 'array', 'max:500', Rule::when($request->has('all_services') && ! $request->boolean('all_services'), ['min:1'])],
            'component_ids.*' => ['integer', 'distinct', Rule::exists('components', 'id')->where(fn ($q) => $q->whereIn('id', PublicComponents::query()->select('id')))],
        ], [
            'component_ids.required_if' => __('Choose at least one service'),
            'component_ids.min' => __('Choose at least one service'),
        ]);
    }

    /**
     * The same for the sign-up form, where "All services" stands ticked above the list. Without a
     * script it is still ticked when a service is chosen below it, and then the choice counts.
     *
     * @return array<string, mixed>
     */
    public static function fromSignUp(Request $request): array
    {
        $data = self::validate($request);

        return empty($data['component_ids']) ? $data : ['all_services' => false] + $data;
    }

    /** "You get mail about 3 of 6 services": the sentence of the save bar and of the confirmation. */
    public static function words(bool $mail, bool $every, int|string $n, int $total): string
    {
        $count = ['n' => $n, 'total' => $total];

        return match (true) {
            $mail && $every => __('You get mail about every service'),
            $mail => __('You get mail about :n of :total services', $count),
            $every => __('You follow every service'),
            default => __('You follow :n of :total services', $count),
        };
    }

    public static function save(Subscriber $subscriber, array $data): void
    {
        DB::transaction(function () use ($subscriber, $data) {
            $subscriber = Subscriber::whereKey($subscriber->id)->lockForUpdate()->firstOrFail();
            $all = (bool) ($data['all_services'] ?? true);
            $ids = array_map('intval', $all ? [] : ($data['component_ids'] ?? []));
            $previous = $subscriber->components()->pluck('components.id')->map(fn ($id) => (int) $id)->all();
            sort($ids);
            sort($previous);
            if ($subscriber->all_services !== $all || $ids !== $previous) {
                $subscriber->update(['all_services' => $all, 'preferences_version' => ($subscriber->preferences_version ?? 0) + 1]);
                $subscriber->components()->sync($ids);
            }
        });
    }
}
