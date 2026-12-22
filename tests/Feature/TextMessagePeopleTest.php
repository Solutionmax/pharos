<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\StatusPage;
use App\Models\TextGroup;
use App\Models\TextNotification;
use App\Models\TextRecipient;
use App\Models\User;
use App\Services\PageContext;
use App\Services\PageDeletion;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakesTwilio;
use Tests\TestCase;

/** Who gets texts: groups, the people in them, and the ticks. */
class TextMessagePeopleTest extends TestCase
{
    use FakesTwilio, RefreshDatabase;

    private const SCREEN = '/admin/subscribers/texts';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->twilio();
        $this->licence();
        $this->textsOn();
        $this->actingAs($this->admin);
    }

    /** @param  array<string, mixed>  $with */
    private function add(TextGroup $group, array $with = [])
    {
        return $this->from(self::SCREEN."?add={$group->id}")->post(self::SCREEN.'/people', $with + [
            'name' => 'Clinic Westpark', 'phone' => '+31 6 12345678', 'group' => $group->id, 'about' => 'all',
        ]);
    }

    public function test_it_starts_with_a_group(): void
    {
        $this->get(self::SCREEN)->assertOk()
            ->assertSeeInOrder(['Who gets texts', 'Tick a group, or one person', 'Start with a group, for example SLA customers. Then add people to it.', 'New group'])
            ->assertDontSee('so an incident costs');

        $this->get(self::SCREEN.'?group=new')->assertOk()->assertSeeInOrder(['<dialog', 'open', 'New group', 'Create group'], false);
        $this->post(self::SCREEN.'/groups', ['name' => ' SLA customers '])->assertRedirect();

        $this->assertSame('SLA customers', TextGroup::sole()->name);
        $this->get(self::SCREEN)->assertSeeInOrder(['0 people, so an incident costs about 0 texts. 0 of 500 used this month.', 'SLA customers', 'empty', '+ Add a person', 'Edit group']);
    }

    public function test_a_group_name_is_used_once_per_page(): void
    {
        TextGroup::create(['name' => 'SLA customers']);
        $other = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);

        foreach (['sla CUSTOMERS', 'Signed up on the page'] as $name) {
            $this->post(self::SCREEN.'/groups', ['name' => $name])->assertSessionHasErrors(['name' => 'There is already a group with this name.']);
        }
        $this->post("/admin/pages/{$other->id}/subscribers/texts/groups", ['name' => 'SLA customers'])->assertSessionHasNoErrors();
        $this->assertSame(2, TextGroup::withoutGlobalScopes()->count());
    }

    public function test_a_group_is_renamed_and_only_an_empty_one_is_removed(): void
    {
        $group = TextGroup::create(['name' => 'SLA']);
        $person = $this->person('+31612345678', 'Clinic', $group);

        $this->put(self::SCREEN."/groups/{$group->id}", ['name' => 'SLA customers'])->assertRedirect();
        $this->assertSame('SLA customers', $group->fresh()->name);
        $this->put(self::SCREEN."/groups/{$group->id}", ['name' => 'sla customers'])->assertSessionHasNoErrors();

        $this->get(self::SCREEN."?group={$group->id}")->assertSee('Edit group')->assertDontSee('form="group-remove"', false);
        $this->delete(self::SCREEN."/groups/{$group->id}");
        $this->assertNotNull($group->fresh());

        $person->delete();
        $this->get(self::SCREEN."?group={$group->id}")->assertSee('form="group-remove"', false);
        $this->delete(self::SCREEN."/groups/{$group->id}")->assertRedirect();
        $this->assertNull($group->fresh());
    }

    public function test_an_added_person_needs_no_code_and_gets_a_welcome_text(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        $this->get(self::SCREEN."?add={$group->id}")->assertOk()
            ->assertSeeInOrder(['Add a person to SLA customers', 'Name', 'Mobile number', 'Group', 'Texts about', 'All services', 'They get a welcome text, and can answer STOP at any time.', 'Add', 'Cancel']);

        $this->add($group)->assertRedirect()->assertSessionHasNoErrors();

        $person = TextRecipient::sole();
        $this->assertTrue($person->enabled);
        $this->assertTrue($person->all_services);
        $this->assertSame('+31612345678', $person->phone);
        $this->assertSame('welcome', TextNotification::sole()->kind);
        $this->get(self::SCREEN)->assertSeeInOrder(['1 person, so an incident costs about 2 texts.', '1 of 1', 'Clinic Westpark', '•••• 5678', 'Edit'])
            ->assertDontSee('12345678');
    }

    public function test_the_number_is_encrypted_and_shows_four_digits_everywhere(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        $this->add($group);
        $row = (array) DB::table('text_recipients')->sole();

        $this->assertStringNotContainsString('12345678', (string) json_encode($row));
        $this->assertStringNotContainsString('12345678', (string) json_encode(TextRecipient::sole()->toArray()));
        $audit = (string) json_encode(AuditEntry::all()->toArray());
        $this->assertStringContainsString('Clinic Westpark', $audit);
        $this->assertStringNotContainsString('12345678', $audit);
    }

    public function test_a_wrong_or_known_number_is_refused_and_not_kept(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        $this->add($group, ['phone' => '06 12345678'])->assertSessionHasErrors(['phone' => 'Start with the country code, for example +31.']);
        $this->assertStringNotContainsString('12345678', (string) json_encode(session()->all()));

        $this->add($group);
        $this->add($group, ['name' => 'Somebody else', 'phone' => '0031612345678'])->assertSessionHasErrors(['phone' => 'This number is already on the list.']);
        $this->assertSame(1, TextRecipient::count());
    }

    public function test_a_number_that_signed_up_itself_becomes_the_added_person(): void
    {
        $signedUp = $this->person('+31612345678', null);
        $group = TextGroup::create(['name' => 'SLA customers']);

        $this->add($group)->assertSessionHasNoErrors();

        $this->assertSame([$signedUp->id, 'Clinic Westpark', $group->id], array_values(TextRecipient::sole()->only(['id', 'name', 'text_group_id'])));
    }

    public function test_editing_keeps_the_number_unless_a_new_one_is_typed(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        $team = TextGroup::create(['name' => 'On call team']);
        $person = $this->person('+31612345678', 'Clinic', $group, ['stopped_at' => now()]);

        $this->get(self::SCREEN."?person={$person->id}")->assertOk()->assertSee('placeholder="•••• 5678"', false)->assertSee('Save')->assertSee('Remove')
            ->assertDontSee('They get a welcome text');
        $this->put(self::SCREEN."/people/{$person->id}", ['name' => 'Clinic Westpark', 'phone' => '', 'group' => $team->id, 'about' => 'all'])->assertSessionHasNoErrors();

        $person->refresh();
        $this->assertSame(['Clinic Westpark', $team->id, '+31612345678'], [$person->name, $person->text_group_id, $person->phone]);
        $this->assertNotNull($person->stopped_at);
        $this->assertSame(0, TextNotification::count());

        // Another number is another phone: it never answered STOP, and gets a welcome of its own.
        $this->put(self::SCREEN."/people/{$person->id}", ['name' => 'Clinic Westpark', 'phone' => '+31 6 87654321', 'group' => $team->id, 'about' => 'all'])->assertSessionHasNoErrors();
        $person->refresh();
        $this->assertSame('+31687654321', $person->phone);
        $this->assertNull($person->stopped_at);
        $this->assertTrue($person->enabled);
        $this->assertSame(1, TextNotification::where('kind', 'welcome')->count());
    }

    public function test_texts_can_be_about_one_service(): void
    {
        $mail = ComponentGroup::create(['name' => 'Email', 'visible' => true]);
        $hidden = ComponentGroup::create(['name' => 'Backoffice', 'visible' => false]);
        $loose = Component::create(['name' => 'Website', 'enabled' => true]);
        $inside = Component::create(['name' => 'Billing', 'component_group_id' => $hidden->id, 'enabled' => true]);
        $group = TextGroup::create(['name' => 'SLA customers']);

        $this->get(self::SCREEN."?add={$group->id}")->assertSeeInOrder(['All services', 'Website', 'Email'])->assertDontSee('Backoffice')->assertDontSee('Billing');
        foreach (["service:{$hidden->id}", "component:{$inside->id}", 'service:999', 'nonsense'] as $about) {
            $this->add($group, ['about' => $about])->assertSessionHasErrors('about');
        }
        $this->add($group, ['about' => "service:{$mail->id}"])->assertSessionHasNoErrors();
        $person = TextRecipient::sole();
        $this->assertFalse($person->all_services);
        $this->assertSame($mail->id, $person->component_group_id);

        $this->put(self::SCREEN."/people/{$person->id}", ['name' => 'Clinic', 'phone' => '', 'group' => $group->id, 'about' => "component:{$loose->id}"])->assertSessionHasNoErrors();
        $this->assertNull($person->fresh()->component_group_id);
        $this->assertSame([$loose->id], $person->components()->pluck('components.id')->all());
    }

    public function test_texts_go_on_about_the_components_of_a_service_that_is_removed(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        foreach (['/admin/services/', '/api/v1/groups/'] as $i => $path) {
            $mail = ComponentGroup::create(['name' => 'Email '.$i, 'visible' => true]);
            $queue = Component::create(['name' => 'Queue', 'component_group_id' => $mail->id, 'enabled' => true]);
            $empty = ComponentGroup::create(['name' => 'Nothing in it '.$i, 'visible' => true]);
            $person = $this->person('+3161234567'.$i, 'Sam', $group, ['all_services' => false, 'component_group_id' => $mail->id]);
            $other = $this->person('+3168765432'.$i, 'Alex', $group, ['all_services' => false, 'component_group_id' => $empty->id]);
            [, $token] = ApiToken::issue('API', User::where('role', UserRole::Admin)->firstOrFail());
            foreach ([$mail, $empty] as $service) {
                $i === 0 ? $this->delete($path.$service->id)->assertRedirect() : $this->withToken($token)->deleteJson($path.$service->id)->assertNoContent();
            }

            $this->assertSame([$queue->id], $person->components()->pluck('components.id')->all());
            $this->assertNull($queue->fresh()->component_group_id);
            $this->assertFalse($person->fresh()->all_services);
            $this->assertTrue($other->fresh()->all_services);
        }
    }

    public function test_a_choice_of_several_services_survives_an_edit(): void
    {
        $a = Component::create(['name' => 'Website', 'enabled' => true]);
        $b = Component::create(['name' => 'IMAP', 'enabled' => true]);
        $person = $this->person('+31612345678', 'Sam', null, ['all_services' => false]);
        $person->components()->sync([$a->id, $b->id]);

        $this->get(self::SCREEN."?person={$person->id}")->assertSee('2 services');
        $this->put(self::SCREEN."/people/{$person->id}", ['name' => 'Samuel', 'phone' => '', 'group' => $person->text_group_id, 'about' => 'keep'])->assertSessionHasNoErrors();

        $this->assertFalse($person->fresh()->all_services);
        $this->assertSame(2, $person->components()->count());
    }

    public function test_ticking_a_person_and_a_group(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        $a = $this->person('+31612345678', 'Clinic', $group);
        $b = $this->person('+31612345679', 'Bakery', $group);

        $this->put(self::SCREEN."/people/{$a->id}/tick", ['on' => '0'])->assertRedirect();
        $this->assertFalse($a->fresh()->enabled);
        $this->get(self::SCREEN)->assertSee('1 of 2')->assertSee('data-some', false)->assertSee('1 person, so an incident costs about 2 texts.');

        $this->put(self::SCREEN."/groups/{$group->id}/tick", ['on' => '1']);
        $this->assertTrue($a->fresh()->enabled);
        $this->put(self::SCREEN."/groups/{$group->id}/tick", ['on' => '0']);
        $this->assertSame([false, false], [$a->fresh()->enabled, $b->fresh()->enabled]);
    }

    public function test_someone_who_answered_stop_cannot_be_ticked(): void
    {
        $person = $this->person('+31612345678', 'Garden', null, ['enabled' => false, 'stopped_at' => now()]);

        $this->get(self::SCREEN)->assertSeeInOrder(['0 of 1', 'Garden', 'Answered STOP'])->assertSee('disabled', false);
        $this->put(self::SCREEN."/people/{$person->id}/tick", ['on' => '1']);

        $this->assertFalse($person->fresh()->enabled);
        $this->assertNotNull($person->fresh()->stopped_at);
    }

    public function test_sign_ups_have_a_group_of_their_own_when_everyone_may(): void
    {
        $person = $this->person('+31612345678', null);
        $this->get(self::SCREEN)->assertDontSee('Signed up on the page');

        $this->textsOn('all');
        $this->get(self::SCREEN)->assertSeeInOrder(['Signed up on the page', '1 of 1', '•••• 5678', 'Remove'])->assertDontSee('Edit group');
        $this->put(self::SCREEN.'/groups/signed-up/tick', ['on' => '0'])->assertRedirect();
        $this->assertFalse($person->fresh()->enabled);

        $this->delete(self::SCREEN."/people/{$person->id}")->assertRedirect();
        $this->assertSame(0, TextRecipient::count());
    }

    public function test_removing_a_person_removes_everything_about_them(): void
    {
        $group = TextGroup::create(['name' => 'SLA customers']);
        $this->add($group);
        $person = TextRecipient::sole();
        $person->components()->sync([Component::create(['name' => 'Website'])->id]);

        $this->delete(self::SCREEN."/people/{$person->id}")->assertRedirect();

        foreach (['text_recipients', 'text_notifications', 'component_text_recipient'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame('Clinic Westpark', AuditEntry::where('action', 'text_person.removed')->sole()->subject_label);
    }

    public function test_a_viewer_reads_and_an_editor_of_another_page_gets_nothing(): void
    {
        $page = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        $url = "/admin/pages/{$page->id}/subscribers/texts";
        [$group, $person] = app(PageContext::class)->run($page->id, function () {
            $group = TextGroup::create(['name' => 'Harbour team']);

            return [$group, $this->person('+31612345678', 'Robin', $group)];
        });
        $actions = [
            ['post', "$url/groups"], ['put', "$url/groups/{$group->id}"], ['delete', "$url/groups/{$group->id}"], ['put', "$url/groups/{$group->id}/tick"],
            ['post', "$url/people"], ['put', "$url/people/{$person->id}"], ['delete', "$url/people/{$person->id}"], ['put', "$url/people/{$person->id}/tick"],
        ];

        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach($page->id, ['role' => 'viewer']);
        $this->actingAs($viewer)->get($url)->assertOk()->assertSee('Robin')->assertDontSee('+ Add a person')->assertDontSee('New group')->assertDontSee('>Edit<', false)->assertDontSee('>Settings</a>', false);
        $elsewhere = User::factory()->create(['role' => UserRole::User]);
        $elsewhere->statusPages()->attach(StatusPage::defaultId(), ['role' => 'editor']);
        // A page they have no role on does not exist for them.
        foreach ([[$viewer, 403], [$elsewhere, 404]] as [$user, $status]) {
            foreach ($actions as [$method, $path]) {
                $this->actingAs($user)->{$method}($path, ['name' => 'x', 'on' => '0'])->assertStatus($status);
            }
        }
        $this->actingAs($elsewhere)->get($url)->assertNotFound();

        // On their own page, with the ids of the other one.
        foreach ([['put', "/groups/{$group->id}"], ['delete', "/groups/{$group->id}"], ['put', "/people/{$person->id}"], ['delete', "/people/{$person->id}"], ['put', "/people/{$person->id}/tick"], ['put', "/groups/{$group->id}/tick"]] as [$method, $path]) {
            $this->actingAs($elsewhere)->{$method}(self::SCREEN.$path, ['name' => 'x', 'phone' => '', 'group' => $group->id, 'about' => 'all', 'on' => '0'])->assertNotFound();
        }
        $own = $this->person('+31612345670', 'Kim');
        $this->actingAs($elsewhere)->put(self::SCREEN."/people/{$own->id}", ['name' => 'Kim', 'phone' => '', 'group' => $group->id, 'about' => 'all'])->assertSessionHasErrors('group');
        $this->assertTrue($person->fresh() === null || TextRecipient::withoutGlobalScopes()->find($person->id)->enabled);
    }

    public function test_a_page_takes_its_people_with_it(): void
    {
        $page = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        app(PageContext::class)->run($page->id, function () {
            $person = $this->person('+31612345678');
            TextNotification::create(['text_recipient_id' => $person->id, 'kind' => 'welcome']);
            DB::table('text_usage')->insert(['status_page_id' => app(PageContext::class)->id(), 'month' => '2026-12', 'used' => 3]);
        });
        $kept = $this->person('+31612345678');

        app(PageDeletion::class)->delete($page);

        $this->assertSame([$kept->id], TextRecipient::withoutGlobalScopes()->pluck('id')->all());
        foreach (['text_groups' => 1, 'text_notifications' => 0, 'text_usage' => 0] as $table => $left) {
            $this->assertSame($left, DB::table($table)->count(), $table);
        }
    }

    public function test_the_same_number_can_be_on_two_pages(): void
    {
        $page = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        $this->person('+31612345678');
        app(PageContext::class)->run($page->id, fn () => $this->person('+31612345678'));

        $this->assertSame(2, TextRecipient::withoutGlobalScopes()->where('phone_key', PhoneNumber::key('+31612345678'))->count());
    }

    public function test_two_at_once_get_an_answer_and_no_error_page(): void
    {
        $this->textsOn();
        $group = TextGroup::create(['name' => 'On call team']);
        // Another request that comes in between the check and the row.
        TextGroup::creating(function (TextGroup $new): void {
            DB::table('text_groups')->insert(['status_page_id' => StatusPage::defaultId(), 'name' => $new->name]);
        });
        $this->actingAs($this->admin)->post(self::SCREEN.'/groups', ['name' => 'Partners'])
            ->assertSessionHasErrors(['name' => 'There is already a group with this name.']);

        TextRecipient::creating(function (TextRecipient $new): void {
            DB::table('text_recipients')->insert(['phone' => 'x', 'status_page_id' => StatusPage::defaultId()] + $new->only(['name', 'phone_key', 'last4']));
        });
        $this->actingAs($this->admin)->post(self::SCREEN.'/people', ['name' => 'Second', 'phone' => '+31612345678', 'group' => $group->id, 'about' => 'all'])
            ->assertSessionHasErrors(['phone' => 'This number is already on the list.']);
        $this->assertSame(0, TextNotification::count());
    }
}
