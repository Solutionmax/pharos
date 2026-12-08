<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class IncidentFormTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'Admin', 'email' => 'admin@example.net', 'password' => Hash::make('correct-horse-battery')]);
    }

    public function test_the_form_offers_only_public_and_internal_visibility(): void
    {
        $this->actingAs($this->user)->get('/admin/incidents/create')
            ->assertOk()
            ->assertSee('value="public"', false)
            ->assertSee('value="internal"', false)
            ->assertDontSee('value="authenticated"', false);
    }

    public function test_the_form_post_still_accepts_a_stored_authenticated_value(): void
    {
        $this->actingAs($this->user)->post('/admin/incidents', [
            'name' => 'Old habit', 'message' => 'Noted.', 'status' => 1, 'impact' => 'minor', 'visibility' => 'authenticated',
        ])->assertRedirect('/admin/incidents');

        $this->assertSame('authenticated', Incident::firstOrFail()->visibility);
    }

    public function test_a_message_is_bounded_at_twenty_thousand_characters(): void
    {
        $post = fn (int $length) => $this->actingAs($this->user)->post('/admin/incidents', [
            'name' => 'Long', 'message' => str_repeat('a', $length), 'status' => 1, 'impact' => 'minor', 'visibility' => 'public',
        ]);

        $post(20001)->assertSessionHasErrors('message');
        $this->assertSame(0, Incident::count());

        $post(20000)->assertSessionHasNoErrors();
        $this->assertSame(1, Incident::count());
    }

    public function test_an_update_message_is_bounded_at_twenty_thousand_characters(): void
    {
        $incident = Incident::create(['name' => 'Long', 'status' => 1, 'occurred_at' => now()]);
        $post = fn (int $length) => $this->actingAs($this->user)->post("/admin/incidents/{$incident->id}/update", [
            'status' => 2, 'message' => str_repeat('a', $length),
        ]);

        $post(20001)->assertSessionHasErrors('message');
        $this->assertSame(0, $incident->updates()->count());

        $post(20000)->assertSessionHasNoErrors();
        $this->assertSame(1, $incident->updates()->count());
    }

    public function test_a_component_id_that_does_not_exist_is_dropped_not_a_500(): void
    {
        $real = Component::create(['name' => 'Web', 'status' => 1, 'source' => 'manual', 'enabled' => true]);

        $this->actingAs($this->user)->post('/admin/incidents', [
            'name' => 'Partial', 'message' => 'Looking into it.', 'status' => 1, 'impact' => 'minor', 'visibility' => 'public',
            'components' => [$real->id => 4, 999 => 4],
        ])->assertRedirect('/admin/incidents');

        $incident = Incident::firstOrFail();
        $this->assertSame([$real->id], $incident->components()->pluck('components.id')->all());
        $this->assertSame(4, $real->fresh()->status->value);
    }

    /**
     * The form's per-component <select> always posts something, even the
     * "leave unchanged" option (value=""). Picking a real status for one
     * component while leaving others on "unchanged" must not fail the whole
     * request with "The components.N field must be an integer."
     */
    public function test_leaving_a_component_unchanged_does_not_fail_validation(): void
    {
        $affected = Component::create(['name' => 'API', 'status' => 1, 'source' => 'manual', 'enabled' => true]);
        $unchanged = Component::create(['name' => 'Website', 'status' => 1, 'source' => 'manual', 'enabled' => true]);

        $this->actingAs($this->user)->post('/admin/incidents', [
            'name' => 'API outage', 'message' => 'Investigating.', 'status' => 1, 'impact' => 'major', 'visibility' => 'public',
            'components' => [$affected->id => 4, $unchanged->id => ''],
        ])->assertRedirect('/admin/incidents');

        $incident = Incident::firstOrFail();
        $this->assertSame([$affected->id], $incident->components()->pluck('components.id')->all());
        $this->assertSame(4, $affected->fresh()->status->value);
        $this->assertSame(1, $unchanged->fresh()->status->value);
    }

    /** A validation failure for an unrelated field must not silently reset every component choice. */
    public function test_a_validation_failure_keeps_the_chosen_component_statuses(): void
    {
        $component = Component::create(['name' => 'API', 'status' => 1, 'source' => 'manual', 'enabled' => true]);

        $this->actingAs($this->user)->from('/admin/incidents/create')->followingRedirects()->post('/admin/incidents', [
            'name' => '', // required, so this fails validation
            'message' => 'Investigating.', 'status' => 1, 'impact' => 'major', 'visibility' => 'public',
            'components' => [$component->id => 4],
        ])
            ->assertSee('selected', false)
            ->assertSee('value="4" selected', false);

        $this->assertSame(0, Incident::count());
    }

    /**
     * An incident goes live and is mailed the moment it is saved. One dated 12 days
     * ahead was published at once and the page read "12 d so far"; planned work is
     * what maintenance is for.
     */
    public function test_an_incident_cannot_start_in_the_future(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        $post = fn (string $startedAt) => $this->actingAs($this->user)->post('/admin/incidents', [
            'name' => 'Planned work', 'message' => 'Later on.', 'status' => 1, 'impact' => 'minor', 'visibility' => 'public', 'occurred_at' => $startedAt,
        ]);

        $post('2026-12-20T10:00')->assertSessionHasErrors(['occurred_at' => self::FUTURE]);
        $post('2026-12-08T12:10')->assertSessionHasErrors(['occurred_at' => self::FUTURE]);
        $this->assertSame(0, Incident::count());

        $post('2026-12-08T12:04')->assertSessionHasNoErrors();
        $post('2026-12-08T09:30')->assertSessionHasNoErrors();
        $this->assertSame(2, Incident::count(), 'A clock a few minutes ahead and a backdated start are fine.');
    }

    /**
     * A template fills the form with its placeholders; one left in was published as
     * "SMTP is down for {{ who }}" and mailed.
     */
    public function test_a_placeholder_left_from_a_template_is_refused_and_named(): void
    {
        $this->actingAs($this->user)->post('/admin/incidents', [
            'name' => '{{ component }} is down for {{who}}', 'message' => 'Mail waits for {{ who }}.',
            'status' => 1, 'impact' => 'minor', 'visibility' => 'public',
        ])->assertSessionHasErrors([
            'name' => 'Fill in what the template left open before publishing: {{ component }}, {{ who }}.',
            'message' => 'Fill in what the template left open before publishing: {{ who }}.',
        ]);
        $this->assertSame(0, Incident::count());

        $this->post('/admin/incidents', [
            'name' => 'SMTP is down for everyone', 'message' => 'Braces alone are fine: {x} and {{ }}.',
            'status' => 1, 'impact' => 'minor', 'visibility' => 'public',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, Incident::count());
    }

    private const FUTURE = 'An incident cannot start in the future: it goes live and reaches subscribers at once. For planned work, schedule maintenance instead.';
}
