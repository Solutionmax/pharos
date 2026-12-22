<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Enums\UserRole;
use App\Http\Middleware\ResolveStatusPage;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\PageContext;
use App\Services\SignInStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesTwilio;
use Tests\TestCase;

/**
 * The lock of a private page, walked route by route. Every address the router
 * knows is visited for a private page, without the password and without a key,
 * and must be closed and say nothing about the page.
 *
 * The routes come from the router, so an address added later is walked too. One
 * that answers without resolving a page has to be listed below, with the reason
 * it shows nothing of a page, before this test passes again.
 */
class PrivatePageRoutesTest extends TestCase
{
    use FakesTwilio, RefreshDatabase;

    /**
     * Addresses that belong to the installation, not to a status page, and why
     * they may answer without the lock. Everything under /admin needs an account
     * and is left out of the walk as a whole.
     */
    private const INSTALLATION_WIDE = [
        'GET up' => 'Health check: a fixed answer, nothing about a page.',
        'GET .well-known/security.txt' => 'One file for the installation: the security contact.',
        'GET storage/{path}' => 'Uploaded files under names nobody can guess.',
        'GET cron/run' => 'Runs the scheduler; answers with timings only.',
        'POST api/cron' => 'Runs the scheduler; answers with timings only.',
        'GET api/v1/probe/jobs' => 'Probe locations, signed with their own credential.',
        'POST api/v1/probe/results' => 'Probe locations, signed with their own credential.',
        'GET agent' => 'The server agent script: the same for every page, names none.',
        'POST api/v1/agent/report' => 'Server agents, signed with their own key; answers a status code only.',
        'GET sanctum/csrf-cookie' => 'A CSRF cookie, no content.',
    ];

    /** Every name and title the page holds starts with this. */
    private const NEEDLE = 'Hidden Harbour';

    private const EMAIL = 'hidden-subscriber@example.test';

    private const DOMAIN = 'status.hidden-harbour.test';

    /** @var array<string, string> route parameter => value */
    private array $values = [];

    public static function modes(): array
    {
        return [
            'default page, uncached routes' => ['default', false],
            'default page, compiled routes' => ['default', true],
            'second page by path and domain, uncached routes' => ['second', false],
            'second page by path and domain, compiled routes' => ['second', true],
        ];
    }

    #[DataProvider('modes')]
    public function test_every_public_route_of_a_private_page_is_closed_and_names_nothing(string $mode, bool $compiled): void
    {
        $page = $this->privatePage($mode);
        if ($compiled) {
            $router = app('router');
            $router->setCompiledRoutes($router->getRoutes()->compile());
            app('url')->setRoutes($router->getRoutes());
        }

        $walked = 0;
        $seen = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            $method = collect($route->methods())->first(fn (string $m) => $m !== 'HEAD');
            $key = $method.' '.$uri;
            if ($uri === 'admin' || str_starts_with($uri, 'admin/')) {
                // The administration needs an account. Its doors (sign in, reset,
                // invitation) answer anyone. With a private default page they carry
                // neither its brand nor what is on it.
                if (! in_array('auth', $route->gatherMiddleware(), true)) {
                    [$url] = $this->urlFor($route, 'default', $page);
                    $this->assertNamesNoPage($this->call($method, $url), "{$key} ({$url})");
                }

                continue;
            }
            if (! in_array(ResolveStatusPage::class, $route->gatherMiddleware(), true)) {
                $this->assertArrayHasKey($key, self::INSTALLATION_WIDE, "{$key} answers without resolving a status page, so the lock of a private page never sees it. Give it ResolveStatusPage, or list it in INSTALLATION_WIDE with the reason it shows nothing of a page.");
                $seen[] = $key;

                continue;
            }

            [$url, $central, $door] = $this->urlFor($route, $mode, $page);
            // A fresh address each time: the throttles count per address, and a
            // 429 would hide the answer the lock gives.
            $response = $this->withServerVariables(['REMOTE_ADDR' => '10.20.'.intdiv($walked, 250).'.'.($walked % 250 + 1)])->call($method, $url);
            $api = str_starts_with($uri, 'api/') || str_contains((string) $route->getName(), 'api.features.');
            $this->assertClosed($response, $key, $url, $door, $mode === 'second' && $central, ! $central && $api);
            $walked++;
        }

        $this->assertSame([], array_values(array_diff(array_keys(self::INSTALLATION_WIDE), $seen)), 'INSTALLATION_WIDE lists a route that no longer exists.');
        $this->assertGreaterThan(80, $walked);
    }

    /** A published private page with a service, an incident, planned work and a subscriber, all named after the needle. */
    private function privatePage(string $mode): StatusPage
    {
        User::factory()->create(['role' => UserRole::Admin]);
        $page = $mode === 'default'
            ? StatusPage::default()
            : StatusPage::create(['name' => 'placeholder', 'slug' => 'hidden-harbour', 'is_published' => true, 'domain' => self::DOMAIN]);
        $page->forceFill([
            'name' => self::NEEDLE.' Page',
            'is_published' => true,
            'is_private' => true,
            'private_password' => 'correct horse battery',
        ])->save();

        // The sign in page with its "Right now" panel, the most it can say about the default page.
        Setting::put(SignInStatus::SETTING, SignInStatus::STATUS);
        app(PageContext::class)->run($page->id, function () {
            Setting::put('brand.name', self::NEEDLE.' Brand');
            $group = ComponentGroup::create(['name' => self::NEEDLE.' Group', 'visible' => true]);
            $component = Component::create(['name' => self::NEEDLE.' Database', 'component_group_id' => $group->id]);
            $incident = Incident::create(['name' => self::NEEDLE.' Outage', 'status' => IncidentStatus::Investigating, 'visibility' => 'public', 'occurred_at' => now()->subHour()]);
            $incident->updates()->create(['status' => IncidentStatus::Investigating, 'message' => self::NEEDLE.' message']);
            $incident->components()->attach($component->id, ['status' => 3]);
            $maintenance = Maintenance::create(['title' => self::NEEDLE.' Upgrade', 'message' => self::NEEDLE.' work', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'announce_minutes' => 1440]);
            $subscriber = Subscriber::create(['email' => self::EMAIL, 'token' => 'hidden-token', 'verified_at' => now()]);

            // Everyone may sign up for texts, so only the lock can close those routes.
            $this->textsOn('all');
            $texted = $this->person('+31612345678', null);
            $this->values = [
                'textRecipient' => (string) $texted->id,
                'component' => (string) $component->id,
                'group' => (string) $group->id,
                'incident' => (string) $incident->id,
                'maintenance' => (string) $maintenance->id,
                'subscriber' => (string) $subscriber->id,
                'kind' => 'components',
                'id' => (string) $component->id,
                'token' => 'not-a-heartbeat-token',
            ];
        });
        $this->values['slug'] = $page->slug;

        return $page;
    }

    /**
     * The address of a route for the private page. Routes with a slug are asked
     * on the installation URL; the others on the page's own domain when it has
     * one, else on the installation URL.
     *
     * @return array{0: string, 1: bool, 2: string} the URL, whether it is on the installation host, and the path of the lock screen there
     */
    private function urlFor(RouteDefinition $route, string $mode, StatusPage $page): array
    {
        $path = preg_replace_callback('/\{(\w+)\??\}/', function (array $match) use ($route) {
            $this->assertArrayHasKey($match[1], $this->values, "The walk does not know what to put in {{$match[1]}} of {$route->uri()}. Teach it, so this route is checked too.");

            return rawurlencode($this->values[$match[1]]);
        }, $route->uri());
        $path = '/'.ltrim((string) $path, '/');
        $bySlug = in_array('slug', $route->parameterNames(), true);
        $central = $mode === 'default' || $bySlug;

        return [($central ? 'http://localhost' : 'https://'.self::DOMAIN).$path, $central, $bySlug ? '/status/'.$page->slug.'/access' : '/access'];
    }

    /**
     * @param  bool  $hideDomain  asked by its slug on the installation URL: the page's own domain must not show either
     * @param  bool  $beforeAnyPage  the API on a custom domain, refused before a page is chosen
     */
    private function assertClosed(TestResponse $response, string $key, string $url, string $door, bool $hideDomain, bool $beforeAnyPage): void
    {
        $status = $response->getStatusCode();
        $context = "{$key} ({$url}) answered {$status}";

        if ($status === 200) {
            $this->assertStringContainsString('data-private-lock', (string) $response->getContent(), "{$context} with something other than the lock screen.");
        } elseif (in_array($status, [301, 302, 303], true)) {
            $location = (string) $response->headers->get('Location');
            $this->assertSame($door, parse_url($location, PHP_URL_PATH), "{$context} and sent the visitor to {$location} instead of the lock screen.");
        } else {
            $this->assertContains($status, [401, 403, 404, 405, 419, 429], "{$context}, which is not a closed door.");
        }

        $body = $this->body($response);
        $headers = (string) json_encode($response->headers->all());
        $this->assertNamesNoPage($response, $context, [self::NEEDLE]);
        if ($hideDomain) {
            $this->assertStringNotContainsString(self::DOMAIN, $body.$headers, "{$context} and gives away the page's domain.");
        }

        // Every answer from inside the page carries the private headers.
        if (! $beforeAnyPage) {
            $cache = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cache, "{$context} without Cache-Control no-store.");
            $this->assertStringContainsString('private', $cache, "{$context} without Cache-Control private.");
            $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'), "{$context} without X-Robots-Tag noindex.");
        }
    }

    /**
     * Neither the body nor a header holds the page's name, its services, its
     * incidents, its planned work or a subscriber.
     *
     * @param  list<string>  $needles  what to look for besides the subscriber; every name by default except the brand
     */
    private function assertNamesNoPage(TestResponse $response, string $context, array $needles = []): void
    {
        $needles = [...($needles ?: array_map(fn (string $what) => self::NEEDLE.' '.$what, ['Page', 'Brand', 'Database', 'Group', 'Outage', 'Upgrade', 'message', 'work'])), self::EMAIL];
        $body = $this->body($response);
        $headers = (string) json_encode($response->headers->all());
        foreach ($needles as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $body, "{$context} and its body names the page ({$needle}).");
            $this->assertStringNotContainsStringIgnoringCase($needle, $headers, "{$context} and its headers name the page ({$needle}).");
        }
    }

    private function body(TestResponse $response): string
    {
        $content = $response->baseResponse->getContent();

        return $content === false ? $response->streamedContent() : (string) $content;
    }
}
