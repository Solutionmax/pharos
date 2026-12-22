<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\StatusPageSetting;
use App\Models\User;
use App\Services\PageContext;
use App\Services\TextChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesTwilio;
use Tests\TestCase;

/** Setting text messages up: the plan, the Twilio account, who may do it. */
class TextMessageSettingsTest extends TestCase
{
    use FakesTwilio, RefreshDatabase;

    private const SCREEN = '/admin/subscribers/texts/settings';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->twilio();
        $this->licence();
    }

    /** @param  array<string, mixed>  $with */
    private function save(array $with = []): TestResponse
    {
        return $this->actingAs($this->admin)->from(self::SCREEN)->put(self::SCREEN, $with + [
            'mode' => 'some', 'text_sid' => self::SID, 'text_token' => self::AUTH, 'text_from' => '+31 97 0102 80001', 'text_limit' => '500',
        ]);
    }

    public function test_the_row_on_the_subscribers_screen_offers_to_set_it_up(): void
    {
        $this->actingAs($this->admin)->get('/admin/subscribers')->assertOk()
            ->assertSeeInOrder(['Email', 'Every incident update, and planned maintenance.', 'Webhook', 'The same news, posted to a system of theirs.', 'Text message', 'Off', 'Supported', 'Only when an incident is reported, and when it is resolved.', 'Set up']);
    }

    public function test_setting_up_checks_the_account_and_switches_texts_on(): void
    {
        $this->actingAs($this->admin)->get(self::SCREEN)->assertOk()
            ->assertSeeInOrder(['Text messages', 'Who gets texts?', 'Only people I choose', 'Everyone who signs up', 'Your Twilio account', 'Account SID', 'Auth token', 'Twilio number', 'Monthly limit', '500 texts', 'Save and switch on', 'Cancel'])
            ->assertDontSee('Switch off');

        $this->save()->assertRedirect('/admin/subscribers/texts')->assertSessionHasNoErrors();

        $this->assertTrue(TextChannel::on());
        $this->assertFalse(TextChannel::everyone());
        $this->assertSame(self::SENDER, TextChannel::from());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/IncomingPhoneNumbers.json')
            && $request['PhoneNumber'] === self::SENDER
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(self::SID.':'.self::AUTH)));

        $this->actingAs($this->admin)->get('/admin/subscribers')->assertSeeInOrder(['Text message', 'On', '0 people. 0 of 500 texts this month.', 'Manage'])->assertDontSee('Set up');
        $this->actingAs($this->admin)->get(self::SCREEN)->assertSee('Switch off')->assertDontSee('Save and switch on');
    }

    public function test_the_token_is_encrypted_and_never_shown_again(): void
    {
        $this->save();

        $stored = (string) StatusPageSetting::where('key', TextChannel::TOKEN)->value('value');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::AUTH, $stored);
        $this->assertSame(self::AUTH, TextChannel::token());
        $this->assertStringNotContainsString(self::AUTH, (string) json_encode(AuditEntry::all()->toArray()));
        $this->assertStringNotContainsString(substr($stored, 0, 40), (string) json_encode(AuditEntry::all()->toArray()));

        $page = $this->actingAs($this->admin)->get(self::SCREEN)->assertOk()->getContent();
        $this->assertStringNotContainsString(self::AUTH, $page);
        $this->assertStringNotContainsString($stored, $page);
    }

    public function test_an_empty_token_keeps_the_stored_one(): void
    {
        $this->save();
        $this->save(['text_token' => '', 'text_limit' => '80'])->assertSessionHasNoErrors();

        $this->assertSame(self::AUTH, TextChannel::token());
        $this->assertSame(80, TextChannel::limit());
    }

    public function test_the_first_time_a_token_is_needed(): void
    {
        $this->save(['text_token' => ''])->assertRedirect(self::SCREEN)->assertSessionHasErrors('text_token');

        $this->assertFalse(TextChannel::on());
        Http::assertNothingSent();
    }

    public function test_a_refused_check_says_what_is_wrong_and_changes_nothing(): void
    {
        $wrong = [
            'text_token' => [Http::response(['code' => 20003, 'message' => 'Authenticate', 'status' => 401], 401), 'Twilio does not accept this Account SID with this auth token.'],
            'text_from' => [Http::response(['incoming_phone_numbers' => []]), 'This number is not on that Twilio account.'],
            'text_sid' => [Http::response('Bad gateway', 502), 'Twilio did not answer. Try again in a moment.'],
        ];
        foreach ($wrong as $field => [$answer, $message]) {
            $this->twilio(null, $answer);
            $this->save()->assertRedirect(self::SCREEN)->assertSessionHasErrors([$field => $message]);
            $this->assertFalse(TextChannel::on());
            $this->assertNull(StatusPageSetting::where('key', TextChannel::TOKEN)->value('value'));
        }

        $this->twilio(null, Http::response(['incoming_phone_numbers' => [['phone_number' => self::SENDER, 'capabilities' => ['voice' => true, 'sms' => false]]]]));
        $this->save()->assertSessionHasErrors(['text_from' => 'This Twilio number cannot send texts.']);

        $this->twilio(null, fn () => throw new ConnectionException('cURL error 28 for https://api.twilio.com/'.self::SID));
        $this->save()->assertSessionHasErrors(['text_sid' => 'Twilio did not answer. Try again in a moment.']);
        $this->assertFalse(TextChannel::on());
    }

    public function test_the_fields_are_checked_before_anyone_is_called(): void
    {
        $this->save(['text_sid' => '../../evil'])->assertSessionHasErrors('text_sid');
        $this->save(['text_from' => '0612345678'])->assertSessionHasErrors('text_from');
        $this->save(['text_limit' => '0'])->assertSessionHasErrors('text_limit');
        $this->save(['mode' => 'nobody'])->assertSessionHasErrors('mode');
        $this->save(['mode' => 'all', 'text_countries' => 'Netherlands'])->assertSessionHasErrors('text_countries');

        Http::assertNothingSent();
    }

    public function test_the_typed_token_is_not_kept_after_a_refusal(): void
    {
        $this->save(['text_sid' => 'nope']);

        $this->assertStringNotContainsString(self::AUTH, (string) json_encode(session()->all()));

        $this->twilio(null, Http::response('Bad gateway', 502));
        $this->save()->assertSessionHasInput('text_sid', self::SID);
        $this->assertStringNotContainsString(self::AUTH, (string) json_encode(session()->all()));
    }

    public function test_a_changed_setting_is_in_the_audit_log_without_the_token(): void
    {
        $this->save();
        $seen = (int) AuditEntry::max('id');
        $this->save(['text_limit' => '900', 'text_token' => 'another-token']);

        $lines = AuditEntry::where('id', '>', $seen)->get()->mapWithKeys(fn (AuditEntry $line) => [$line->subject_label => $line->getAttribute('changes')['value']]);
        $this->assertEquals(['subscribers.text_limit' => ['from' => '500', 'to' => '900'], 'subscribers.text_token' => ['from' => '****', 'to' => '****']], $lines->all());
    }

    public function test_part_of_a_calling_code_is_no_country(): void
    {
        foreach (['+3', '21', '+31, +8'] as $typed) {
            $this->save(['mode' => 'all', 'text_countries' => $typed])->assertSessionHasErrors('text_countries');
        }
        // One island of +1 is a choice someone can make.
        $this->save(['mode' => 'all', 'text_countries' => '+1876, +31'])->assertSessionHasNoErrors();
        $this->assertSame(['+1876', '+31'], TextChannel::countries());
    }

    public function test_countries_are_calling_codes_and_start_with_the_senders(): void
    {
        $this->save(['mode' => 'all'])->assertSessionHasNoErrors();
        $this->assertSame(['+31'], TextChannel::countries());

        $this->save(['mode' => 'all', 'text_countries' => '31, +0032;+49  +31'])->assertSessionHasNoErrors();
        $this->assertSame(['+31', '+32', '+49'], TextChannel::countries());
        $this->actingAs($this->admin)->get(self::SCREEN)->assertSee('value="+31, +32, +49"', false);
    }

    public function test_switching_off_keeps_the_people_and_the_account(): void
    {
        $this->save();
        $this->person('+31612345678');
        $this->actingAs($this->admin)->post(self::SCREEN.'/off')->assertRedirect('/admin/subscribers');

        $this->assertFalse(TextChannel::on());
        $this->assertSame(self::AUTH, TextChannel::token());
        $this->assertSame(1, AuditEntry::where('action', 'subscribers.text_enabled')->count());
        $this->assertSame(1, AuditEntry::where('action', 'subscribers.text_disabled')->count());
        // People are kept, so the way to them (and to removing them) stays.
        $this->actingAs($this->admin)->get('/admin/subscribers')->assertSeeInOrder(['Text message', 'Off', 'Manage']);
    }

    public function test_without_a_supported_key_it_cannot_be_switched_on(): void
    {
        $this->licence([]);

        $this->actingAs($this->admin)->get('/admin/subscribers')->assertSee('Text message')->assertSee('/admin/branding#plan', false)->assertDontSee('Set up');
        $this->actingAs($this->admin)->get(self::SCREEN)->assertRedirect('/admin/subscribers');
        $this->save();

        $this->assertFalse(TextChannel::on());
        Http::assertNothingSent();
    }

    public function test_when_the_plan_ends_texts_go_on_until_they_are_switched_off(): void
    {
        $this->save();
        $this->licence(expires: '2026-09-01');

        $line = 'Your plan no longer includes text messages. Texts keep going out; once you switch them off they cannot be switched on again.';
        $this->assertTrue(TextChannel::on());
        $this->actingAs($this->admin)->get('/admin/subscribers')->assertSee($line);
        $this->actingAs($this->admin)->get(self::SCREEN)->assertOk()->assertSee($line);
        $this->save(['text_limit' => '90'])->assertSessionHasNoErrors();
        $this->assertSame(90, TextChannel::limit());

        $this->actingAs($this->admin)->post(self::SCREEN.'/off');
        $this->save();
        $this->assertFalse(TextChannel::on());
    }

    public function test_the_account_is_for_page_administrators(): void
    {
        $page = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        $url = "/admin/pages/{$page->id}/subscribers/texts";
        foreach (['viewer' => 403, 'editor' => 403, 'admin' => 200] as $role => $status) {
            $user = User::factory()->create(['role' => UserRole::User]);
            $user->statusPages()->attach($page->id, ['role' => $role]);
            $this->actingAs($user)->get("$url/settings")->assertStatus($status);
            // A page they have no role on does not exist for them.
            $this->actingAs($user)->get(self::SCREEN)->assertNotFound();
            if ($role !== 'admin') {
                $this->actingAs($user)->put("$url/settings", ['mode' => 'all'])->assertForbidden();
                $this->actingAs($user)->post("$url/settings/off")->assertForbidden();
                $this->actingAs($user)->get("/admin/pages/{$page->id}/subscribers")->assertOk()->assertSee('Text message')->assertDontSee('Set up');
            }
        }
    }

    public function test_every_page_has_an_account_of_its_own(): void
    {
        $page = StatusPage::create(['name' => 'Beta', 'slug' => 'beta', 'is_published' => true]);
        $this->save();

        $this->assertFalse(app(PageContext::class)->run($page->id, fn () => TextChannel::on()));
        $this->actingAs($this->admin)->get("/admin/pages/{$page->id}/subscribers/texts/settings")->assertOk()->assertDontSee(self::SID);
    }

    public function test_an_install_that_touches_nothing_has_texts_off(): void
    {
        $this->assertFalse(TextChannel::on());
        $this->assertFalse(TextChannel::open());
        $this->assertNull(Setting::get(TextChannel::KEY));
    }
}
