<?php

namespace App\Http\Middleware;

use App\Models\StatusPage;
use App\Services\Localization;
use App\Services\PageContext;
use App\Services\PrivatePages;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResolveStatusPage
{
    public function handle(Request $request, Closure $next)
    {
        $route = $request->route();
        $id = $route->parameter('statusPage');
        $slug = $route->parameter('slug');
        $admin = $request->is('admin/*');
        $protectedRead = str_starts_with(preg_replace('/^page\./', '', (string) $route->getName()), 'api.features.');
        $api = $request->is('api/*') || $protectedRead;
        $explicit = $id !== null || $slug !== null;
        $page = $id !== null ? StatusPage::findOrFail($id)
            : ($slug !== null ? StatusPage::where('slug', $slug)->firstOrFail() : StatusPage::default());

        // Custom hosts select public pages only; administration stays central.
        $host = strtolower($request->getHost());
        $central = strtolower((string) parse_url(config('app.url'), PHP_URL_HOST));
        abort_if($api && $host !== $central, 404);
        if (! $admin && ! $api && $host !== $central) {
            $domainPage = StatusPage::where('domain', $host)->firstOrFail();
            abort_if($explicit && $domainPage->id !== $page->id, 404);
            $page = $domainPage;
        }
        if ($admin) {
            if (! $request->user()) {
                return redirect()->guest(route('admin.login'));
            }
            abort_unless($request->user()->canAccessPage($page->id), 404);
            abort_if($host !== $central, 404);
        } else {
            $unsubscribe = str_ends_with((string) $route->getName(), 'unsubscribe')
                || str_contains($route->uri(), 'unsubscribe/');
            $writeApi = $api && ! $request->isMethod('GET');
            abort_if(! $unsubscribe && ! $writeApi && ! $protectedRead && (! $page->is_published || $page->archived_at), 404);
            abort_if($protectedRead && $page->archived_at, 404);
            abort_if($writeApi && $page->archived_at, 404);
        }

        // A private page stays on the address it was asked on: sending a visitor
        // who has no pass on to the page's own domain would name that domain.
        if (! $admin && ! $api && $request->isMethod('GET') && ! $page->is_private
            && in_array($route->getName(), ['status', 'page.status'], true)
            && $page->domain && ($host !== $page->domain || $explicit)) {
            $query = $request->getQueryString();

            return redirect()->away($page->publicUrl().'/'.($query ? '?'.$query : ''));
        }

        // These select a context; they are not controller method arguments.
        $route->forgetParameter('statusPage');
        $route->forgetParameter('slug');
        $request->attributes->set('explicit_status_page', $explicit);

        return app(PageContext::class)->run($page->id, function () use ($page, $request, $next, $admin) {
            $publicLocale = ! $request->is('admin/*', 'api/*') || str_ends_with((string) $request->route()->getName(), 'status-page.preview');
            $responseLocale = $publicLocale ? Localization::page() : app()->getLocale();
            // Every public way into a page passes the lock of a private one here.
            $handle = $admin ? fn () => $next($request) : fn () => app(PrivatePages::class)->guard($request, $page, $next);
            $response = $publicLocale ? Localization::run(Localization::page(), $handle) : $handle();
            if ($response instanceof StreamedResponse && $callback = $response->getCallback()) {
                $response->setCallback(fn () => app(PageContext::class)->run($page->id,
                    fn () => Localization::run($responseLocale, $callback)));
            }

            return $response;
        });
    }
}
