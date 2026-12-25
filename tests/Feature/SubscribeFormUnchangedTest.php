<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Channels came in 1.5. An install that never switches one on must not see a
 * single byte of the "Get notified" form change: the fixtures are the form as
 * 1.4 rendered it, captured before the channels existed.
 */
class SubscribeFormUnchangedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        User::create(['name' => 'Admin', 'email' => 'admin@example.net', 'password' => Hash::make('correct-horse-battery')]);

        // The numbers of the fixtures, given: MySQL does not start again at 1 for every test.
        $group = ComponentGroup::forceCreate(['id' => 1, 'name' => 'Mail', 'visible' => true, 'position' => 1]);
        Component::forceCreate(['id' => 1, 'name' => 'IMAP', 'component_group_id' => $group->id, 'position' => 1, 'enabled' => true]);
        Component::forceCreate(['id' => 2, 'name' => 'Website', 'position' => 2, 'enabled' => true]);
    }

    /** From the button to the theme switch beside it: the whole form and its popover. */
    protected function form(string $html): string
    {
        $start = strpos($html, '<details class="updates"');
        $end = strpos($html, '<button class="theme-toggle"');
        $this->assertNotFalse($start, 'The "Get notified" form is missing.');
        $this->assertNotFalse($end);

        // The token is the visitor's session, different on every run.
        return (string) preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value=""', substr($html, $start, $end - $start));
    }

    protected function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/subscribe-form/'.$name.'.html'));
    }

    public function test_with_only_email_on_the_form_is_what_it_was(): void
    {
        $this->assertSame($this->fixture('email-only'), $this->form($this->get('/')->assertOk()->getContent()));
    }

    public function test_with_only_email_on_a_visitor_with_a_session_sees_what_they_did(): void
    {
        // A visitor with a session and what they typed, as after the redirect back from a refusal.
        $page = $this->withCookie(config('session.cookie'), 'visitor')
            ->withSession(['_old_input' => ['email' => 'not-an-address']])
            ->get('/')->assertOk();

        $this->assertSame($this->fixture('email-only-session'), $this->form($page->getContent()));
    }
}
