<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\PrivatePages;
use App\Services\PrivatePass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A throttle without a name of its own counts on Laravel's request signature
 * alone (the domain and the address, or the signed in user), so every such
 * limit used to share one counter: opening the sign-up form a few times used
 * up the sign-ups, and those used up the password reset.
 */
class RateLimitBucketsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'harbour-lights-42';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        User::factory()->create(['role' => UserRole::Admin]);
    }

    public function test_opening_the_sign_up_form_does_not_use_up_the_sign_ups(): void
    {
        // The form fetches its token each time it opens; five of those used to
        // leave the first real sign-up with a 429.
        for ($i = 0; $i < 6; $i++) {
            $this->get('/subscribe/token')->assertOk();
        }

        $this->post('/subscribe', ['email' => 'first@example.net'])->assertRedirect('/');
    }

    public function test_used_up_sign_ups_leave_the_other_forms_alone(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/subscribe', ['email' => "n{$i}@example.net"])->assertRedirect('/');
        }
        $this->post('/subscribe', ['email' => 'n6@example.net'])->assertStatus(429);

        // The same address, every other form: each counts on its own.
        $this->get('/subscribe/token')->assertOk();
        $this->post(route('admin.password.email'), ['email' => 'unknown@example.com'])->assertRedirect();

        $page = StatusPage::default();
        $page->forceFill(['is_published' => true, 'is_private' => true, 'private_password' => self::PASSWORD])->save();
        PrivatePages::renewKey($page);

        $this->get('/access')->assertOk()->assertSee('Enter the password');
        $this->post('/access', ['password' => self::PASSWORD])->assertRedirect('/')->assertCookie(PrivatePass::COOKIE);
    }

    public function test_a_used_up_password_reset_leaves_the_sign_up_alone(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('admin.password.email'), ['email' => 'unknown@example.com'])->assertRedirect();
        }
        $this->post(route('admin.password.email'), ['email' => 'unknown@example.com'])->assertStatus(429);

        $this->post('/subscribe', ['email' => 'first@example.net'])->assertRedirect('/');
    }

    public function test_every_throttled_route_counts_in_a_bucket_of_its_own(): void
    {
        $unnamed = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'throttle:')) {
                    continue;
                }
                $parameters = explode(',', substr($middleware, strlen('throttle:')));
                $named = count($parameters) === 1 && RateLimiter::limiter($parameters[0]) !== null;
                $keyed = count($parameters) === 3 && $parameters[2] !== '';
                if (! $named && ! $keyed) {
                    $unnamed[] = implode('|', $route->methods()).' '.$route->uri().' '.$middleware;
                }
            }
        }

        $this->assertSame([], $unnamed, 'These throttles share one counter with every other unnamed throttle.');
    }
}
