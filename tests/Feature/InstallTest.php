<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InstallTest extends TestCase
{
    use RefreshDatabase;

    protected array $valid = [
        'setup_key' => 'test-installation-secret',
        'site' => 'Acme Hosting',
        'name' => 'Raymon',
        'email' => 'raymon@example.net',
        'password' => 'correct-horse-battery-staple',
        'password_confirmation' => 'correct-horse-battery-staple',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('pharos.setup_key', 'test-installation-secret');
    }

    public function test_a_visitor_without_the_installation_key_cannot_claim_the_site(): void
    {
        $this->from('/admin/install')->post('/admin/install', [...$this->valid, 'setup_key' => 'wrong'])
            ->assertRedirect('/admin/install')
            ->assertSessionHasErrors('setup_key');
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    /** QA of 1.5.0-beta.1: a mistyped key ended on a bare 403 page and the form was gone. */
    public function test_a_wrong_key_returns_to_the_form_with_the_rest_kept(): void
    {
        $this->from('/admin/install')->post('/admin/install', [...$this->valid, 'setup_key' => 'wrong'])
            ->assertSessionHasErrors(['setup_key' => 'That is not the installation key. Copy it again from the file named below.'])
            ->assertSessionHasInput('site', 'Acme Hosting')
            ->assertSessionHasInput('email', 'raymon@example.net')
            // Secrets never go into the session.
            ->assertSessionMissing('_old_input.setup_key')
            ->assertSessionMissing('_old_input.password');

        $this->followingRedirects()->from('/admin/install')->post('/admin/install', [...$this->valid, 'setup_key' => 'wrong'])
            ->assertOk()
            ->assertSee('value="Acme Hosting"', false)
            ->assertSee('That is not the installation key.')
            ->assertSee('aria-describedby="setup_key-error setup_key-help"', false);
    }

    private function existingAdmin(): User
    {
        return User::create([
            'name' => 'Someone',
            'email' => 'someone@example.net',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
    }

    public function test_a_fresh_install_sends_the_root_url_to_setup(): void
    {
        $this->get('/')->assertRedirect(route('admin.install'));
    }

    public function test_a_fresh_install_sends_the_login_form_to_setup(): void
    {
        $this->get('/admin/login')->assertRedirect(route('admin.install'));
    }

    public function test_it_creates_the_administrator_names_the_page_and_signs_them_in(): void
    {
        $this->post('/admin/install', $this->valid)
            ->assertRedirect(route('admin.install.done'));

        $user = User::sole();

        $this->assertSame('Raymon', $user->name);
        $this->assertSame('raymon@example.net', $user->email);
        $this->assertTrue(Hash::check('correct-horse-battery-staple', $user->password));
        $this->assertSame('Acme Hosting', Setting::get('brand.name'));
        $this->assertAuthenticatedAs($user);
    }

    /** QA of 1.5.0-beta.1: the feed, widget, incident page and reports still said "Status page". */
    public function test_the_name_typed_at_installation_names_the_default_page_too(): void
    {
        $this->assertSame('Status page', StatusPage::default()->name);

        $this->post('/admin/install', $this->valid);

        $this->assertSame('Acme Hosting', StatusPage::default()->name);
        $this->getJson('/widget.json')->assertOk()->assertJsonPath('name', 'Acme Hosting');
        $this->get('/feed.xml')->assertOk()->assertSee('<title>Acme Hosting', false);
    }

    public function test_a_default_page_someone_already_named_keeps_its_name(): void
    {
        StatusPage::default()->update(['name' => 'Customer portal']);

        $this->post('/admin/install', $this->valid);

        $this->assertSame('Customer portal', StatusPage::default()->name);
        $this->assertSame('Acme Hosting', Setting::get('brand.name'));
    }

    public function test_the_setup_screen_is_gone_once_an_account_exists(): void
    {
        $this->existingAdmin();

        $this->get('/admin/install')->assertRedirect(route('admin.login'));
    }

    /**
     * The guard that matters. Without it the setup form stays a permanent
     * unauthenticated route for creating administrators.
     */
    public function test_it_refuses_to_create_a_second_administrator(): void
    {
        $this->existingAdmin();

        $this->post('/admin/install', $this->valid)
            ->assertRedirect(route('admin.login'));

        $this->assertSame(1, User::count());
        $this->assertGuest();
    }

    public function test_it_rejects_a_short_password(): void
    {
        $this->post('/admin/install', [...$this->valid, 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');

        $this->assertSame(0, User::count());
    }

    public function test_it_rejects_a_mistyped_confirmation(): void
    {
        $this->post('/admin/install', [...$this->valid, 'password_confirmation' => 'something-else-entirely'])
            ->assertSessionHasErrors('password');

        $this->assertSame(0, User::count());
    }

    public function test_the_status_page_works_again_once_installed(): void
    {
        $this->post('/admin/install', $this->valid);

        $this->get('/')->assertOk()->assertSee('Acme Hosting');
    }

    public function test_the_wizard_takes_a_time_zone_and_defaults_to_utc(): void
    {
        $this->get('/admin/install')->assertOk()
            ->assertSee('<option value="UTC" selected', false)
            ->assertSee('Europe/Amsterdam');

        $this->post('/admin/install', $this->valid);
        $this->assertSame('UTC', Setting::get('app.timezone'));
    }

    public function test_the_wizard_stores_the_chosen_time_zone(): void
    {
        $this->post('/admin/install', [...$this->valid, 'timezone' => 'Europe/Amsterdam'])
            ->assertRedirect(route('admin.install.done'));

        $this->assertSame('Europe/Amsterdam', Setting::get('app.timezone'));
    }

    public function test_the_wizard_refuses_an_unknown_time_zone(): void
    {
        $this->post('/admin/install', [...$this->valid, 'timezone' => 'Not/AZone'])
            ->assertSessionHasErrors('timezone');

        $this->assertSame(0, User::count());
    }

    public function test_the_setup_screen_is_step_six_of_the_installer_journey(): void
    {
        $this->get('/admin/install')->assertOk()
            ->assertSee('Step 6 of 7')
            ->assertSee('Create my account and finish')
            ->assertSee('name="setup_key"', false)
            ->assertSee('data-pi-password', false);
    }

    public function test_after_the_account_it_shows_the_done_screen_once_then_the_overview(): void
    {
        Setting::put('checks.last_run_at', now()->toIso8601String());

        $this->followingRedirects()->post('/admin/install', $this->valid)
            ->assertOk()
            ->assertSee('Acme Hosting is live.')
            ->assertSee(config('database.default') === 'sqlite' ? 'SQLite' : 'MySQL')
            ->assertSee('Running')
            ->assertSee(route('admin.overview'), false);

        $this->get('/admin/install/done')->assertRedirect(route('admin.overview'));
    }

    public function test_the_done_screen_says_when_the_scheduler_has_not_run_yet(): void
    {
        $this->followingRedirects()->post('/admin/install', $this->valid)
            ->assertOk()
            ->assertSee('Waiting for the first run');
    }

    public function test_the_done_screen_needs_a_signed_in_administrator(): void
    {
        $this->existingAdmin();

        $this->get('/admin/install/done')->assertRedirect(route('admin.login'));
    }
}
