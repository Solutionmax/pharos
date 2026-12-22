<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TextGroup;
use App\Models\TextRecipient;
use App\Services\Audit;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\TextBudget;
use App\Services\TextChannel;
use App\Services\TextNotifier;
use App\Support\PhoneNumber;
use App\Support\TextTopics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Who gets texts: groups, the people in them, and a tick for each. The dialogs
 * are part of the page (?add=, ?person=, ?group=), so they work without a
 * script. A number goes in and never comes out: screens and the audit log have
 * its last four digits.
 */
class TextPeopleController extends Controller
{
    /** The list calls the sign ups this, so no group of people may be. */
    public const SIGNED_UP = 'Signed up on the page';

    private const GROUP_TAKEN = 'There is already a group with this name.';

    private const NUMBER_TAKEN = 'This number is already on the list.';

    public function index(Request $request, TextBudget $budget)
    {
        $everyone = TextChannel::everyone();
        $edit = $request->user()->canEditPage(app(PageContext::class)->id());
        $person = $edit ? TextRecipient::query()->whereNotNull('text_group_id')->find($request->integer('person')) : null;
        $group = $edit ? TextGroup::query()->withCount('people')->find($request->integer('group')) : null;

        return view('admin.texts.people', [
            'groups' => TextGroup::query()->with('people')->orderBy('id')->get(),
            'signedUp' => $everyone ? TextRecipient::query()->whereNull('text_group_id')->orderBy('id')->get() : null,
            'count' => TextRecipient::receiving()->count(),
            'used' => $budget->used(),
            'limit' => TextChannel::limit(),
            'on' => TextChannel::on(),
            'mayEdit' => $edit,
            'opened' => $request->session()->get('text_group') ?: ($request->integer('add') ?: ($person->text_group_id ?? $group->id ?? 0)),
            'person' => $person,
            'addTo' => $edit ? TextGroup::query()->find($request->integer('add')) : null,
            'group' => $group,
            'newGroup' => $edit && $request->query('group') === 'new',
        ]);
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $name = $this->groupName($request);
        $group = $this->once(fn () => TextGroup::create(['name' => $name]), ['name' => __(self::GROUP_TAKEN)]);
        Audit::record('text_group.created', $group);

        return $this->toList($group->id);
    }

    public function updateGroup(Request $request, TextGroup $textGroup): RedirectResponse
    {
        $before = $textGroup->name;
        $name = $this->groupName($request, $textGroup);
        $this->once(fn () => $textGroup->update(['name' => $name]), ['name' => __(self::GROUP_TAKEN)]);
        if ($textGroup->wasChanged('name')) {
            Audit::record('text_group.renamed', $textGroup, ['name' => ['from' => $before, 'to' => $textGroup->name]]);
        }

        return $this->toList($textGroup->id);
    }

    /** Only an empty one: the people in it would lose their texts unseen. */
    public function destroyGroup(TextGroup $textGroup): RedirectResponse
    {
        // One statement, so someone added at the same moment is not left without a group.
        if (TextGroup::query()->whereKey($textGroup->id)->whereDoesntHave('people')->delete() !== 1) {
            return $this->toList($textGroup->id);
        }
        Audit::record('text_group.removed', $textGroup);

        return $this->toList();
    }

    public function tickGroup(Request $request, TextGroup $textGroup): RedirectResponse
    {
        $on = $this->ticked($request);
        // Those who answered STOP too: it is what happens once they come back.
        $textGroup->people()->update(['enabled' => $on]);
        Audit::record($on ? 'text_group.enabled' : 'text_group.disabled', $textGroup);

        return $this->toList($textGroup->id);
    }

    /** The people who signed up on the page, all at once. */
    public function tickSignedUp(Request $request): RedirectResponse
    {
        $on = $this->ticked($request);
        TextRecipient::query()->whereNull('text_group_id')->update(['enabled' => $on]);
        Audit::record($on ? 'text_sign_ups.enabled' : 'text_sign_ups.disabled');

        return $this->toList('signed-up');
    }

    public function store(Request $request, TextNotifier $texts): RedirectResponse
    {
        $data = $this->validated($request);
        $columns = $this->number($request, null);
        // Someone who signed up on the page themselves becomes the person that was added.
        $person = TextRecipient::query()->whereNull('text_group_id')->where('phone_key', $columns['phone_key'])->first() ?? new TextRecipient;
        $person->forceFill($columns + ['name' => $data['name'], 'text_group_id' => $data['group'], 'enabled' => true]);
        $this->once(fn () => $person->save(), ['phone' => __(self::NUMBER_TAKEN)]);
        TextTopics::store($person, $data['about']);
        $texts->welcome($person);
        Audit::record('text_person.added', $person);

        return $this->toList($person->text_group_id);
    }

    public function update(Request $request, TextRecipient $textRecipient, TextNotifier $texts): RedirectResponse
    {
        abort_unless($textRecipient->isChosen(), 404);
        $data = $this->validated($request);
        $columns = $request->filled('phone') ? $this->number($request, $textRecipient) : [];
        $changed = $columns !== [] && $columns['phone_key'] !== $textRecipient->getAttribute('phone_key');

        $textRecipient->forceFill(['name' => $data['name'], 'text_group_id' => $data['group']]);
        if ($changed) {
            // Another phone: it never answered STOP, and has not heard of these texts yet.
            $textRecipient->forceFill($columns + ['enabled' => true, 'stopped_at' => null]);
        }
        $this->once(fn () => $textRecipient->save(), ['phone' => __(self::NUMBER_TAKEN)]);
        TextTopics::store($textRecipient, $data['about']);
        if ($changed) {
            $texts->welcome($textRecipient);
        }
        Audit::record('text_person.updated', $textRecipient, $changed ? ['number' => ['from' => '••••', 'to' => $textRecipient->masked()]] : []);

        return $this->toList($textRecipient->text_group_id);
    }

    /** Erasure: the number, the choices and what was sent go with the row. */
    public function destroy(TextRecipient $textRecipient): RedirectResponse
    {
        Audit::record('text_person.removed', $textRecipient);
        $textRecipient->delete();

        return $this->toList($textRecipient->text_group_id ?? 'signed-up');
    }

    public function tick(Request $request, TextRecipient $textRecipient): RedirectResponse
    {
        // Only they can end a STOP, by texting START.
        if (! $textRecipient->isStopped()) {
            $on = $this->ticked($request);
            $textRecipient->update(['enabled' => $on]);
            Audit::record($on ? 'text_person.enabled' : 'text_person.disabled', $textRecipient);
        }

        return $this->toList($textRecipient->text_group_id ?? 'signed-up');
    }

    /**
     * The database has the last word: two people adding the same at once, or
     * names MySQL takes for the same (Café and Cafe).
     *
     * @template T
     *
     * @param  callable(): T  $save
     * @param  array<string, string>  $taken  field => message
     * @return T
     */
    private function once(callable $save, array $taken): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages($taken);
        }
    }

    private function ticked(Request $request): bool
    {
        return (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
    }

    private function groupName(Request $request, ?TextGroup $group = null): string
    {
        $name = trim((string) $request->validate(['name' => ['required', 'string', 'max:60']])['name']);
        // Compared here, as SQLite and MySQL differ on capitals and accents.
        $taken = TextGroup::query()->when($group, fn (Builder $q) => $q->whereKeyNot($group->id))->pluck('name')
            ->push(self::SIGNED_UP, __(self::SIGNED_UP))
            ->contains(fn (string $other) => mb_strtolower($other) === mb_strtolower($name));
        if ($taken) {
            throw ValidationException::withMessages(['name' => __(self::GROUP_TAKEN)]);
        }

        return $name;
    }

    /** @return array{name: string, group: int, about: string} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'group' => ['required', 'integer', fn ($attribute, $value, $fail) => TextGroup::query()->whereKey($value)->exists() ?: $fail(__('Choose a group.'))],
            'about' => ['required', 'string', fn ($attribute, $value, $fail) => TextTopics::has((string) $value) ?: $fail(__('Choose a service, or All services.'))],
        ]);

        return ['name' => trim($data['name']), 'group' => (int) $data['group'], 'about' => $data['about']];
    }

    /** @return array{phone: string, phone_key: string, last4: string} */
    private function number(Request $request, ?TextRecipient $person): array
    {
        $typed = $request->input('phone');
        $number = is_string($typed) ? PhoneNumber::normalize($typed) : null;
        if ($number === null) {
            throw ValidationException::withMessages(['phone' => __('Start with the country code, for example +31.')]);
        }
        $columns = PhoneNumber::columns($number);
        $known = TextRecipient::query()->where('phone_key', $columns['phone_key'])
            // When adding, a number that signed up itself may become the added person.
            ->when($person, fn (Builder $q) => $q->whereKeyNot($person->id), fn (Builder $q) => $q->whereNotNull('text_group_id'))
            ->exists();
        if ($known) {
            throw ValidationException::withMessages(['phone' => __(self::NUMBER_TAKEN)]);
        }

        return $columns;
    }

    /** Back to the list, with this group open. */
    private function toList(int|string|null $group = null): RedirectResponse
    {
        return redirect()->to(PageUrls::route('admin.subscribers.texts'))->with('text_group', $group);
    }
}
