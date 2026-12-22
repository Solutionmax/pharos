<?php

namespace App\Services;

use App\Models\ApiToken;
use App\Models\StatusPage;
use App\Support\StatelessRoutes;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The lock of a private page. ResolveStatusPage sends every public request of
 * a page through guard(), so a route added later sits behind the lock without
 * anyone having to remember it; PrivatePageRoutesTest walks them all.
 *
 * What opens it: the lock screen itself, the pass a visitor gets for the
 * password (PrivatePass), an admin signed in here who may see the page, a
 * signed link from a mail, the page's key on the feed, badges and widget, and
 * an API token on the API. Writes to the API bring their own credential.
 * Whatever the answer, a proxy may not keep it and a search engine may not
 * index it.
 */
class PrivatePages
{
    /**
     * Does this request ask for a private page by its slug or its own domain? For an
     * error that comes before the page is resolved, such as a limit that trips or an
     * address the router does not know: the page in context is then the default one.
     */
    public static function asked(Request $request): bool
    {
        $slug = $request->route()?->parameter('slug')
            ?? (preg_match('#^status/([^/]+)#', $request->path(), $match) ? $match[1] : null);
        $host = strtolower($request->getHost());
        $foreignHost = $host !== strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
        if (! is_string($slug) && ! $foreignHost) {
            return false;
        }

        return StatusPage::where('is_private', true)
            ->where(fn ($query) => $query
                ->when(is_string($slug), fn ($query) => $query->orWhere('slug', $slug))
                ->when($foreignHost, fn ($query) => $query->orWhere('domain', $host)))
            ->exists();
    }

    /** The lock screen and its two forms answer anyone. */
    public const DOOR = ['private.access', 'private.unlock', 'private.leave'];

    /** Readers that cannot type a password bring the page's key in the address. */
    public const KEYED = ['public.feed', 'public.badge', 'public.widget', 'public.status', 'public.embed'];

    public function __construct(private PrivatePass $pass) {}

    /** Making a page private is part of the Supported plan and up. */
    public static function available(): bool
    {
        return app(License::class)->has(License::FEATURE_MULTI_PAGES);
    }

    /** The page at the root is private: the signed out admin screens then carry none of its brand. */
    public static function defaultIsPrivate(): bool
    {
        return (bool) StatusPage::query()->whereKey(StatusPage::defaultId())->value('is_private');
    }

    public function guard(Request $request, StatusPage $page, Closure $next): Response
    {
        if (! $page->is_private) {
            return $next($request);
        }

        $opener = $this->opener($request, $page);
        $response = $opener === null ? $this->closed($request) : $next($request);

        // An admin looking at the page gets the visitor's pass as well, so the
        // downloads, the feed and the widget, which read no session, open too.
        if ($opener === 'admin' && $this->isPage($request) && $response->getStatusCode() === 200) {
            $response->headers->setCookie($this->pass->issue($request, $page));
        }

        return self::shield($response);
    }

    /** Not kept by a proxy or a CDN, not indexed. */
    public static function shield(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * A path of the current page on the host the request came in on: under
     * /status/{slug} when it was asked by its slug, else at the root. Private
     * pages are not sent on to their own domain, so a pass for one host is
     * never needed on another.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function path(Request $request, string $name, array $parameters = []): string
    {
        $page = app(PageContext::class)->page();

        return $request->attributes->get('explicit_status_page')
            ? route('page.'.$name, ['slug' => $page->slug] + $parameters, false)
            : route($name, $parameters, false);
    }

    /** Where the lock screen sends a visitor once in: the address they asked for, on this host only. */
    public function target(Request $request): string
    {
        $to = $request->input('to');
        $safe = is_string($to) && strlen($to) <= 2000
            && preg_match('#^/(?![/\\\\])#', $to) === 1
            && preg_match('/[\x00-\x1f\x7f\\\\]/', $to) === 0;

        return $safe ? $to : $this->path($request, 'status');
    }

    /** The page's key in an address, compared in constant time; an unreadable key matches nothing. */
    public static function keyMatches(StatusPage $page, mixed $given): bool
    {
        $key = self::key($page);

        return $key !== null && is_string($given) && $given !== '' && strlen($given) <= 128 && hash_equals($key, $given);
    }

    /** The key, or null when there is none or APP_KEY changed since it was made. */
    public static function key(StatusPage $page): ?string
    {
        $key = rescue(fn () => $page->private_key, null, false);

        return is_string($key) && $key !== '' ? $key : null;
    }

    /** A new key; the feed, badges and widget that use the old one stop working. */
    public static function renewKey(StatusPage $page): string
    {
        $key = Str::random(40);
        $page->forceFill(['private_key' => $key])->save();

        return $key;
    }

    /**
     * What to add to the address of the feed, a badge or the widget of the
     * current page: its key when the page is private, nothing otherwise.
     *
     * @return array<string, string>
     */
    public static function keyParameter(): array
    {
        $page = app(PageContext::class)->page();
        $key = $page->is_private ? self::key($page) : null;

        return $key === null ? [] : ['key' => $key];
    }

    /** Which credential opens the page for this request, or null when none does. */
    private function opener(Request $request, StatusPage $page): ?string
    {
        $name = $this->name($request);
        $api = $request->is('api/*') || str_starts_with($name, 'api.features.');

        return match (true) {
            in_array($name, self::DOOR, true) => 'door',
            $this->pass->has($request, $page) => 'pass',
            $this->admin($request, $page) => 'admin',
            $this->signed($request) => 'signed',
            in_array($name, self::KEYED, true) && self::keyMatches($page, $request->query('key')) => 'key',
            // Every write needs an API token or a heartbeat token of its own. A heartbeat
            // also comes as GET (`curl -fsS URL` from cron); its token is the credential.
            $api && (! $request->isMethodSafe() || $request->is('api/v1/heartbeat/*')) => 'write',
            $api && $this->token($request, $page) => 'token',
            default => null,
        };
    }

    /**
     * Closed: the pages people read send them to the lock screen, the API says
     * it needs a token, everything else is not found. None of it names the page.
     */
    private function closed(Request $request): Response
    {
        if ($request->is('api/*') || str_starts_with($this->name($request), 'api.features.')) {
            return response()->json(['message' => 'This status page is private.'], 401);
        }

        if ($this->isPage($request)) {
            $asked = $request->getPathInfo().($request->getQueryString() !== null ? '?'.$request->getQueryString() : '');
            $home = $this->path($request, 'status');

            return redirect()->to($this->path($request, 'private.access', $asked === $home ? [] : ['to' => $asked]));
        }

        return app(ExceptionHandler::class)->render($request, new NotFoundHttpException);
    }

    private function isPage(Request $request): bool
    {
        return $request->isMethod('GET') && in_array($this->name($request), StatelessRoutes::VISITOR_PAGES, true);
    }

    private function admin(Request $request, StatusPage $page): bool
    {
        return $request->hasSession()
            && rescue(fn () => (bool) $request->user()?->canAccessPage($page->getKey()), false, false);
    }

    /** A link from a mail: the route checks a signature, and this one holds. */
    private function signed(Request $request): bool
    {
        $middleware = $request->route()?->gatherMiddleware() ?? [];
        $guarded = collect($middleware)->contains(fn ($m) => is_string($m) && ($m === 'signed' || str_starts_with($m, 'signed:')));

        return $guarded && ($request->hasValidRelativeSignature() || $request->hasValidSignature());
    }

    private function token(Request $request, StatusPage $page): bool
    {
        $plain = $request->bearerToken() ?: $request->header('X-Cachet-Token');
        $token = is_string($plain) && $plain !== '' ? ApiToken::findByPlaintext($plain) : null;

        return $token !== null && TokenAccess::allows($token, $page->getKey());
    }

    private function name(Request $request): string
    {
        return (string) preg_replace('/^page\./', '', (string) $request->route()?->getName());
    }
}
