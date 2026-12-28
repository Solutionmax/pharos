<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Component;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\TextRecipient;
use App\Models\User;
use App\Services\PageUrls;
use App\Services\SubscribeLimits;
use App\Services\TextBudget;
use App\Services\TextChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Timebox;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesTwilio;
use Tests\Support\RecordingTimebox;
use Tests\TestCase;

/** A visitor subscribes a number: proven with a code, and never a way to make this page send texts for someone else. */
class TextMessageSignUpTest extends TestCase
{
    use FakesTwilio, RefreshDatabase;

    private const PHONE = '+31 6 12345678';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        User::factory()->create(['role' => UserRole::Admin]);
        $this->twilio();
        $this->licence();
        $this->textsOn('all');
        StatusPage::default()->forceFill(['is_published' => true])->save();
    }

    /** @param  array<string, mixed>  $with */
    private function ask(string $phone = self::PHONE, array $with = []): TestResponse
    {
        return $this->post('/subscribe/text', $with + ['phone' => $phone, 'all_services' => '1']);
    }

    private function confirm(string $code): TestResponse
    {
        return $this->post('/subscribe/text/confirm', ['text_code' => $code]);
    }

    private function sentCode(): string
    {
        $texts = $this->texts();
        preg_match('/\b\d{6}\b/', end($texts)['Body'], $match);

        return $match[0];
    }

    /** Another visitor: no session, another address. */
    private function visitor(string $ip): static
    {
        $this->flushSession();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_the_whole_way_from_number_to_subscribed(): void
    {
        $this->get('/')->assertOk()->assertSeeInOrder(['for="sub-way-email"', 'Text message', 'Mobile number, with country code', 'Send code', 'All services', 'Choose services', 'We text you a code first.'], false);

        $this->ask()->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertSame('+31612345678', $this->texts()[0]['To']);
        $this->assertSame(0, TextRecipient::count());
        $this->get('/')->assertSee('<details class="updates"  open', false)
            ->assertSeeInOrder(['We sent a code to', '•••• 5678', 'Code from the text', 'Confirm', 'The code works for 10 minutes.', 'Send a new code', 'use another number'])
            ->assertDontSee('12345678');

        $this->confirm($this->sentCode())->assertRedirect('/')->assertSessionHasNoErrors();
        $person = TextRecipient::sole();
        $this->assertSame(['+31612345678', null, null, true, true], [$person->phone, $person->name, $person->text_group_id, $person->enabled, $person->all_services]);
        $this->get('/')->assertSeeInOrder(['You are subscribed', '•••• 5678', 'gets a text when an incident is reported, and when it is resolved.', 'Answer STOP to any text to end it.', 'Choose services'])
            ->assertDontSee('12345678');
        // The code text counted, and no welcome follows a code.
        $this->artisan('pharos:notify');
        $this->assertCount(1, $this->texts());
        $this->assertSame(1, app(TextBudget::class)->used());
    }

    public function test_the_chosen_services_are_kept_and_can_be_changed_from_the_link(): void
    {
        $web = Component::create(['name' => 'Website', 'enabled' => true]);
        $mail = Component::create(['name' => 'IMAP', 'enabled' => true]);
        $this->ask(with: ['all_services' => '0', 'component_ids' => [$web->id]]);
        $this->confirm($this->sentCode());
        $person = TextRecipient::sole();
        $this->assertFalse($person->all_services);
        $this->assertSame([$web->id], $person->components()->pluck('components.id')->all());

        preg_match('#href="([^"]*/subscribe/text/services/[^"]*)"#', $this->get('/')->getContent(), $link);
        $url = html_entity_decode($link[1]);
        $this->get($url)->assertOk()->assertSee('•••• 5678')->assertDontSee('12345678')->assertDontSee('Unsubscribe');
        $this->post($url, ['all_services' => '0', 'component_ids' => [$mail->id]])->assertRedirect();
        $this->assertSame([$mail->id], $person->components()->pluck('components.id')->all());

        $this->get("/subscribe/text/services/{$person->id}")->assertForbidden();
        $this->travel(61)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_every_public_address_is_closed_unless_everyone_may_sign_up(): void
    {
        $person = $this->person('+31612345678', null);
        $url = PageUrls::signedRoute('subscribe.text.services', ['textRecipient' => $person->id], now()->addHour());
        $close = [
            'only chosen people' => fn () => $this->textsOn('some'),
            'switched off' => fn () => TextChannel::switchOff(),
            'the button is off the page' => function () {
                $this->textsOn('all');
                Setting::put('page.show_subscribe', '0');
            },
        ];

        foreach ($close as $why => $how) {
            $how();
            $this->ask()->assertNotFound();
            $this->post('/subscribe/text', ['do' => 'again'])->assertNotFound();
            $this->confirm('123456')->assertNotFound();
            $this->get($url)->assertNotFound();
            $this->post($url, ['all_services' => '1'])->assertNotFound();
            $this->get('/')->assertDontSee('Text message')->assertDontSee('sub-way-text');
            $this->assertSame([], $this->texts(), $why);
        }

        // With only chosen people, and no other channel, there is no form to give a token to.
        Setting::put('page.show_subscribe', '1');
        $this->textsOn('some');
        Setting::put('subscribers.enabled', '0');
        $this->get('/subscribe/token')->assertNotFound();
        $this->textsOn('all');
        $this->get('/subscribe/token')->assertOk();
        $this->get('/')->assertSee('Send code')->assertDontSee('class="ways"', false);
    }

    public function test_only_numbers_from_the_countries_that_may_sign_up(): void
    {
        $this->ask('+1 876 555 0100')->assertSessionHasErrors(['phone' => 'Numbers from this country cannot subscribe here. Email works everywhere.']);
        $this->ask('0612345678')->assertSessionHasErrors(['phone' => 'Start with the country code, for example +31 6 12345678.']);
        $this->ask('')->assertSessionHasErrors('phone');

        $this->assertSame([], $this->texts());
        $this->assertStringNotContainsString('12345678', (string) json_encode(session()->all()));
    }

    public function test_a_known_number_gets_the_same_answer_and_the_same_code(): void
    {
        $this->person('+31612345678', 'Clinic');
        $known = $this->ask();
        $knownPage = $this->get('/')->getContent();
        $this->visitor('198.51.100.7');
        $new = $this->ask('+31 6 99995678');

        $this->assertSame([$known->getStatusCode(), $known->headers->get('Location')], [$new->getStatusCode(), $new->headers->get('Location')]);
        $strip = fn (string $html) => preg_replace('/(name="_token" value|nonce)="[^"]*"/', '', substr($html, (int) strpos($html, '<details class="updates"'), 6000));
        $this->assertSame($strip($knownPage), $strip($this->get('/')->getContent()));
        $this->assertCount(2, $this->texts());
    }

    public function test_an_added_person_who_confirms_keeps_their_name_and_group(): void
    {
        // They answered STOP once; the code arriving shows that they came back.
        $web = Component::create(['name' => 'Website', 'enabled' => true]);
        $person = $this->person('+31612345678', 'Clinic', null, ['stopped_at' => now()->subMonth(), 'all_services' => false]);
        $person->components()->sync([$web->id]);
        $this->ask();
        $this->confirm($this->sentCode());

        $person->refresh();
        $this->assertTrue($person->getsTexts());
        $this->assertFalse($person->all_services);
        $this->assertSame([$web->id], $person->components()->pluck('components.id')->all());
        $this->assertSame('Clinic', $person->name);
        $this->assertNotNull($person->text_group_id);
        $this->assertSame(1, TextRecipient::count());

        // Which services they hear about is the choice of the administrator: no link, and an old link is closed.
        $this->get('/')->assertSee('You are subscribed')->assertDontSee('/subscribe/text/services/');
        $link = PageUrls::signedRoute('subscribe.text.services', ['textRecipient' => $person->id], now()->addMinutes(5));
        $this->get($link)->assertNotFound();
        $this->post($link, ['all_services' => '1'])->assertNotFound();
        $this->assertFalse($person->fresh()->all_services);
    }

    public function test_whom_an_administrator_switched_off_cannot_switch_themselves_on(): void
    {
        $person = $this->person('+31612345678', 'Clinic', null, ['enabled' => false]);
        $this->ask();
        $this->confirm($this->sentCode())->assertSessionHasNoErrors();

        $this->assertFalse($person->fresh()->enabled);
    }

    public function test_a_code_is_stored_hashed_and_the_number_encrypted(): void
    {
        $this->ask();

        $session = (string) json_encode(session()->all());
        $this->assertStringNotContainsString($this->sentCode(), $session);
        $this->assertStringNotContainsString('12345678', $session);
    }

    public function test_a_wrong_code_is_refused_and_five_of_them_end_it(): void
    {
        $this->ask();
        $code = $this->sentCode();
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->confirm($wrong)->assertSessionHasErrors(['text_code' => 'That code does not match. Check the last text.']);
        }

        $this->confirm($code)->assertSessionHasErrors('text_code');
        $this->assertSame(0, TextRecipient::count());
    }

    public function test_attempts_are_counted_outside_the_session(): void
    {
        $this->ask();
        $code = $this->sentCode();
        $before = session()->all();
        for ($i = 0; $i < 5; $i++) {
            // The same session sent again, as parallel requests would.
            $this->withSession($before)->confirm('000000');
        }

        $this->withSession($before)->confirm($code)->assertSessionHasErrors('text_code');
        $this->assertSame(0, TextRecipient::count());
    }

    public function test_a_code_works_ten_minutes_once_and_only_in_the_session_that_asked(): void
    {
        $this->ask();
        $code = $this->sentCode();
        $asked = session()->all();

        $this->visitor('198.51.100.9')->confirm($code)->assertSessionHasErrors('text_code');
        $this->assertSame(0, TextRecipient::count());

        $this->withSession($asked)->travel(10)->minutes();
        $this->travel(1)->seconds();
        $this->confirm($code)->assertSessionHasErrors('text_code');
        $this->assertSame(0, TextRecipient::count());

        $this->travelBack();
        $this->flushSession()->withSession($asked)->confirm($code)->assertSessionHasNoErrors();
        TextRecipient::query()->delete();
        $this->withSession($asked)->confirm($code)->assertSessionHasErrors('text_code');
        $this->assertSame(0, TextRecipient::count());
    }

    public function test_a_new_code_or_another_number(): void
    {
        $this->ask();
        $first = $this->sentCode();
        $this->post('/subscribe/text', ['do' => 'again'])->assertRedirect('/');
        $this->assertCount(1, $this->texts(), 'Not twice within a minute.');
        $this->assertSame($first, $this->sentCode());

        $this->travel(61)->seconds();
        $this->post('/subscribe/text', ['do' => 'again']);
        $this->assertCount(2, $this->texts());
        $this->get('/')->assertSee('New code sent');
        $this->confirm($this->sentCode())->assertSessionHasNoErrors();
        $this->assertSame(1, TextRecipient::count());

        $this->post('/subscribe/text', ['do' => 'other'])->assertRedirect('/');
        $this->get('/')->assertSee('Send code')->assertDontSee('We sent a code to');
    }

    public function test_the_first_code_still_works_when_a_second_one_was_refused(): void
    {
        $this->ask();
        $code = $this->sentCode();
        $this->ask();

        $this->confirm($code)->assertSessionHasNoErrors();
        $this->assertSame(1, TextRecipient::count());
    }

    public function test_one_number_one_address_and_one_page_have_their_share(): void
    {
        // One number, however many visitors ask for it.
        for ($i = 0; $i < 12; $i++) {
            $this->visitor('198.51.100.'.$i)->ask()->assertRedirect('/')->assertSessionHasNoErrors();
            $this->travel(61)->seconds();
        }
        $this->assertCount(SubscribeLimits::TEXT_PER_NUMBER_HOUR[0], $this->texts());

        // One address, however many numbers it types: IPv6 counts per /64, as a client owns all of it.
        $this->twilio();
        for ($i = 0; $i < 9; $i++) {
            $this->travel(3)->minutes();
            $this->visitor('2001:db8:1:2::'.dechex($i + 1))->ask('+31 6 2000000'.$i)->assertRedirect('/')->assertSessionHasNoErrors();
        }
        $this->assertCount(SubscribeLimits::TEXT_PER_IP[0], $this->texts());

        // The page as a whole.
        $this->travel(2)->hours();
        $this->twilio();
        for ($i = 0; $i < SubscribeLimits::TEXT_PER_PAGE_HOUR[0] + 5; $i++) {
            $this->visitor('203.0.113.'.$i)->ask('+31 6 300000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT))->assertRedirect('/');
        }
        $this->assertCount(SubscribeLimits::TEXT_PER_PAGE_HOUR[0], $this->texts());
    }

    public function test_the_route_itself_is_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->confirm('000000');
        }
        $this->confirm('000000')->assertStatus(429);
        $this->ask()->assertRedirect('/');
    }

    public function test_at_the_limit_a_visitor_hears_nothing_special_and_no_code_goes_out(): void
    {
        $this->textsOn('all', 100);
        DB::table('text_usage')->insert(['status_page_id' => StatusPage::defaultId(), 'month' => now()->utc()->format('Y-m'), 'used' => 50]);

        $this->ask()->assertRedirect('/')->assertSessionHasNoErrors();
        $this->get('/')->assertSee('We sent a code to');
        $this->assertSame([], $this->texts());
    }

    /** Random numbers must not use up the texts of the people who did sign up. */
    public function test_codes_never_take_more_than_half_of_what_sign_ups_may_use(): void
    {
        $this->textsOn('all', 200);
        $budget = app(TextBudget::class);
        for ($i = 0; $i < 75; $i++) {
            $this->assertNotNull($budget->take(false, code: true));
        }
        $this->assertNull($budget->take(false, code: true));
        $this->ask()->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertSame([], $this->texts());

        // Nobody who signed up is left out yet, so nothing says that the limit was reached.
        $this->assertNull(DB::table('text_usage')->value('reached_at'));
        $month = $budget->take(false);
        $this->assertNotNull($month);
        $this->assertSame(76, $budget->used());

        // A code Twilio refused makes room again.
        $budget->give($month, code: true);
        $this->assertNotNull($budget->take(false, code: true));
    }

    public function test_a_refusal_at_twilio_looks_the_same_and_does_not_count(): void
    {
        $this->twilio(Http::response(['code' => 21610], 400));
        $this->ask()->assertRedirect('/')->assertSessionHasNoErrors();
        $this->get('/')->assertSee('We sent a code to');

        $this->assertSame(0, app(TextBudget::class)->used());
    }

    public function test_the_answer_takes_the_same_time_and_a_robot_gets_no_text(): void
    {
        $this->app->instance(Timebox::class, $box = new RecordingTimebox);
        config(['pharos.equal_time_ms' => 1500]);
        $this->ask();
        $this->assertSame([1500 * 1000], $box->calls);

        $this->visitor('198.51.100.3')->ask('+31 6 55555555', ['website' => 'https://spam.example'])->assertRedirect('/');
        $this->assertCount(1, $this->texts());
        $this->get('/')->assertSee('We sent a code to');
    }
}
