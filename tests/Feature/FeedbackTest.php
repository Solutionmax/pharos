<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://support.example.test/sm-pharos/feedback';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pharos.feedback_url' => self::URL]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'email' => 'owner@example.com']);
    }

    private function send(array $form = [])
    {
        return $this->actingAs($this->admin)->from('/admin/overview')->post('/admin/feedback', $form + [
            'kind' => 'idea', 'message' => 'Please add a PDF report by mail.', 'email' => 'owner@example.com', 'with_context' => '1',
        ]);
    }

    public function test_an_admin_sees_the_button_and_the_dialog(): void
    {
        $this->actingAs($this->admin)->get('/admin/overview')->assertOk()
            ->assertSee('data-feedback-open', false)->assertSee('id="feedback-dialog"', false)->assertSee('Only what you see here is sent');
    }

    public function test_a_user_without_admin_rights_sees_no_button_and_cannot_post(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $this->actingAs($user)->get('/admin/overview')->assertDontSee('data-feedback-open', false);
        $this->actingAs($user)->post('/admin/feedback', ['kind' => 'idea', 'message' => 'Hello there team', 'email' => 'a@example.com'])->assertForbidden();
    }

    public function test_an_empty_address_removes_the_button(): void
    {
        config(['pharos.feedback_url' => '']);
        $this->actingAs($this->admin)->get('/admin/overview')->assertDontSee('data-feedback-open', false);
    }

    public function test_send_posts_the_message_with_context_and_shows_the_ticket(): void
    {
        Http::fake([self::URL => Http::response(['ticket' => 128], 201)]);

        $this->send()->assertRedirect('/admin/overview')->assertSessionHas('status', fn ($s) => str_contains($s, '#128') && str_contains($s, 'owner@example.com'));

        Http::assertSent(fn (Request $r) => $r->url() === self::URL
            && $r['kind'] === 'idea' && $r['email'] === 'owner@example.com'
            && $r['context']['version'] === config('pharos.version') && isset($r['context']['plan'], $r['context']['address']));
    }

    public function test_without_the_box_no_context_goes_along(): void
    {
        Http::fake([self::URL => Http::response(['ticket' => 7], 201)]);
        $this->send(['with_context' => '0'])->assertSessionHas('status');
        Http::assertSent(fn (Request $r) => $r['context'] === null);
    }

    /** Any 2xx is delivered: a 200, or an answer without a ticket number, is no failure that invites a second ticket. */
    public function test_any_success_status_counts_as_delivered(): void
    {
        Http::fake([self::URL => Http::sequence()->push(['ticket' => 9], 200)->push('', 204)]);

        $this->send()->assertSessionHasNoErrors()->assertSessionHas('status', 'Thanks, your feedback is with the Pharos team (ticket #9). We answer at owner@example.com.');
        $this->send()->assertSessionHasNoErrors()->assertSessionHas('status', 'Thanks, your feedback is with the Pharos team. We answer at owner@example.com.');
    }

    public function test_a_failure_keeps_the_text_and_says_where_to_mail(): void
    {
        Http::fake([self::URL => Http::response(['error' => 'Rejected.'], 422)]);

        $this->send()->assertRedirect('/admin/overview')->assertSessionHasErrors('feedback')->assertSessionHasInput('message', 'Please add a PDF report by mail.');
    }

    public function test_the_message_is_validated_before_anything_is_sent(): void
    {
        Http::fake();
        $this->send(['message' => 'short'])->assertSessionHasErrors('message');
        $this->send(['kind' => 'rant'])->assertSessionHasErrors('kind');
        Http::assertNothingSent();
    }
}
