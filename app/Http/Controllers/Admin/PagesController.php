<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Component;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\StatusPageSetting;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Audit;
use App\Services\FallbackCopy;
use App\Services\License;
use App\Services\PageContext;
use App\Services\PageDeletion;
use App\Services\PageStatus;
use App\Services\PortalOrders;
use App\Services\PrivatePages;
use App\Services\PrivatePass;
use App\Services\Subscriptions;
use App\Services\Uptime;
use App\Support\LicencePlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PagesController extends Controller
{
    public function index(Uptime $uptime, License $license, PageDeletion $deletion, PortalOrders $orders): View|Response
    {
        $pages = StatusPage::query()->withCount('users')->orderBy('name')->get();
        $limit = $license->statusPageLimit();
        $active = $pages->whereNull('archived_at')->count();
        // At the limit a Pages pack is ordered from here; the window itself opens on Branding.
        $canOrder = $orders->orderable('pages_pack');

        $view = view('admin.pages.index', [
            'pageLimit' => $limit,
            'pagesSplit' => LicencePlan::read($license)->pagesSplit(),
            'canOrder' => $canOrder,
            'activePages' => $active,
            'pages' => $pages,
            'states' => PageStatus::worstByPage(),
            // One small query per page for the 90 day figure, inside that page's own scope.
            'uptimes' => $pages->mapWithKeys(fn (StatusPage $page) => [$page->id => app(PageContext::class)->run($page->id, function () use ($uptime) {
                $bars = $uptime->barsFor(Component::query()->where('enabled', true)->get());

                return Uptime::average(array_map($uptime->percentageOf(...), $bars));
            })])->all(),
            'openIncidents' => Incident::query()->withoutGlobalScope('status_page')->whereNull('resolved_at')
                ->groupBy('status_page_id')->selectRaw('status_page_id, count(*) as total')->pluck('total', 'status_page_id')->all(),
            'subscriberCounts' => Subscriber::query()->withoutGlobalScope('status_page')->active()
                ->groupBy('status_page_id')->selectRaw('status_page_id, count(*) as total')->pluck('total', 'status_page_id')->all(),
            'defaultPageId' => StatusPage::defaultId(),
            'deleteCounts' => $deletion->countsByPage(),
            // A page without its own row falls back to on, so only explicit "off" rows matter.
            'subscriptionsOff' => StatusPageSetting::query()
                ->where('key', Subscriptions::KEY)->where('value', '0')
                ->pluck('status_page_id')->all(),
        ]);

        // When the shop cannot answer, the order button leads to the website, by a redirect
        // that follows its form: the page policy has to allow that one origin.
        return $canOrder && $limit !== null && $active >= $limit
            ? response($view)->header('Content-Security-Policy', SecurityHeaders::policy(formAction: PortalOrders::websiteOrigin()))
            : $view;
    }

    public function create(License $license): View|RedirectResponse
    {
        // A form the server will refuse on submit helps nobody: explain the limit instead.
        if ($this->atCapacity($license)) {
            return redirect()->route('admin.pages.index')->withErrors(['page' => 'This installation has reached its status page limit. Archive a page, or see Branding for plans with more pages.']);
        }

        return view('admin.pages.form', [
            'statusPage' => new StatusPage,
            'users' => $this->assignableUsers(),
            'assignedUserIds' => [],
        ]);
    }

    public function store(Request $request, License $license): RedirectResponse
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($data, $license): void {
            $this->lockDefaultPage();
            $this->ensureCapacity($license);

            $page = new StatusPage([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'tag_label' => $data['tag_label'] ?? null,
                'tag_color' => $data['tag_color'] ?? null,
                'domain' => $data['domain'] ?? null,
                'is_published' => $data['is_published'] ?? false,
            ]);
            $access = $this->applyPrivate($page, $data);
            $page->save();
            $page->users()->sync($data['user_ids'] ?? []);
            // Opt in per page: a new page must not start mailing people until someone decides it should.
            app(PageContext::class)->run($page->id, fn () => Setting::put(Subscriptions::KEY, '0'));
            $this->recordPrivate($page, $access);
        });

        return redirect()->route('admin.pages.index')->with('status', __(':name created.', ['name' => $data['name']]));
    }

    public function edit(StatusPage $statusPage): View
    {
        return view('admin.pages.form', [
            'statusPage' => $statusPage,
            'users' => $this->assignableUsers(),
            'assignedUserIds' => $statusPage->users()->pluck('users.id')->all(),
        ]);
    }

    public function update(Request $request, StatusPage $statusPage, License $license): RedirectResponse
    {
        $data = $this->validated($request, $statusPage);
        $wasPrivate = $statusPage->is_private;

        DB::transaction(function () use ($request, $statusPage, $data, $license): void {
            $reactivate = $statusPage->archived_at !== null && $request->boolean('reactivate');

            if ($reactivate) {
                $this->lockDefaultPage();
                $this->ensureCapacity($license);
            }

            $statusPage->fill([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'tag_label' => array_key_exists('tag_label', $data) ? $data['tag_label'] : $statusPage->tag_label,
                'tag_color' => array_key_exists('tag_color', $data) ? $data['tag_color'] : $statusPage->tag_color,
                'domain' => $data['domain'] ?? null,
                'is_published' => $statusPage->archived_at !== null && ! $reactivate
                    ? false
                    : ($data['is_published'] ?? false),
            ]);

            if ($reactivate) {
                $statusPage->archived_at = null;
            }

            $access = $this->applyPrivate($statusPage, $data);
            $statusPage->save();
            $statusPage->users()->sync($data['user_ids'] ?? []);
            $this->recordPrivate($statusPage, $access);
        });

        if ($statusPage->is_private && ! $wasPrivate) {
            app(FallbackCopy::class)->forget($statusPage);
        }

        return redirect()->route('admin.pages.index')->with('status', __(':name saved.', ['name' => $data['name']]));
    }

    /** A new key for the feed, badges and widget of a private page; the old one stops working. */
    public function renewKey(StatusPage $statusPage): RedirectResponse
    {
        abort_unless($statusPage->is_private, 404);

        PrivatePages::renewKey($statusPage);
        Audit::record('status_page.key_renewed', $statusPage);

        return redirect()->route('admin.pages.edit', $statusPage)
            ->with('status', 'New key made. The feed, badges and widget with the old key stop working.');
    }

    public function archive(StatusPage $statusPage): RedirectResponse
    {
        abort_if($statusPage->getKey() === StatusPage::defaultId(), 403, 'The default status page cannot be archived.');

        $statusPage->update([
            'archived_at' => now(),
            'is_published' => false,
        ]);

        return redirect()->route('admin.pages.index')->with('status', __(':name archived.', ['name' => $statusPage->name]));
    }

    public function destroy(StatusPage $statusPage, PageDeletion $deletion): RedirectResponse
    {
        abort_if($statusPage->getKey() === StatusPage::defaultId(), 403, 'The default status page cannot be deleted.');

        $deletion->delete($statusPage);

        return redirect()->route('admin.pages.index')->with('status', __(':name deleted.', ['name' => $statusPage->name]));
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?StatusPage $statusPage = null): array
    {
        $domain = $this->normaliseDomain($request->input('domain'));
        $request->merge([
            'slug' => strtolower(trim((string) $request->input('slug'))),
            'domain' => $domain,
        ]);

        $domainChanged = $domain !== $statusPage?->domain;
        $domainConfirmation = $domain !== null && $domainChanged ? ['required', 'accepted'] : ['nullable'];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'tag_label' => ['nullable', 'string', 'max:24', ...($statusPage?->getKey() === StatusPage::defaultId() ? [] : ['not_regex:/^default$/i'])],
            'tag_color' => ['nullable', Rule::in(array_keys(StatusPage::TAG_COLORS))],
            'slug' => [
                'required',
                'string',
                'max:100',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                ...($statusPage ? [Rule::in([$statusPage->slug])] : []),
                Rule::unique('status_pages', 'slug')->ignore($statusPage),
            ],
            'domain' => [
                'nullable',
                'string',
                'max:253',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && ($value === strtolower((string) parse_url(config('app.url'), PHP_URL_HOST))
                        || filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)) {
                        $fail('Use a valid customer host name different from the central installation host.');
                    }
                },
                Rule::unique('status_pages', 'domain')->ignore($statusPage),
            ],
            'domain_verified' => $domainConfirmation,
            'is_published' => ['sometimes', 'boolean'],
            'reactivate' => ['sometimes', 'boolean'],
            'user_ids' => ['sometimes', 'array'],
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')],
            'is_private' => ['sometimes', 'boolean'],
            'private_password' => ['nullable', 'string', 'min:8', 'max:64'],
            'private_remember' => ['sometimes', Rule::in(array_keys(PrivatePass::REMEMBER))],
        ]);

        // Switching private on takes the Supported plan, and a password the
        // first time. A page that is private already keeps its lock, and its
        // controls, when the plan ends: it never opens by itself.
        if ($data['is_private'] ?? false) {
            if (! $statusPage?->is_private && ! PrivatePages::available()) {
                throw ValidationException::withMessages(['is_private' => __('Private pages are part of the Supported plan.')]);
            }
            if (blank($data['private_password'] ?? null) && blank($statusPage?->private_password)) {
                throw ValidationException::withMessages(['private_password' => __('Choose a password of at least 8 characters.')]);
            }
        }

        return $data;
    }

    /**
     * The lock of a page as the form left it. An empty password keeps the one
     * there is; a new one signs every visitor out (PrivatePass).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> what changed, for the audit log, without the password
     */
    protected function applyPrivate(StatusPage $page, array $data): array
    {
        $changes = [];
        $private = (bool) ($data['is_private'] ?? false);
        if ($private !== (bool) $page->is_private) {
            $changes['private'] = ['from' => $page->is_private ? 'On' : 'Off', 'to' => $private ? 'On' : 'Off'];
        }
        $page->is_private = $private;

        if (filled($data['private_password'] ?? null)) {
            // Hashed here, not left to the cast: a password that happens to look like a hash stays a password.
            $page->private_password = Hash::make($data['private_password']);
            $changes['password'] = 'changed';
        }

        $remember = $data['private_remember'] ?? $page->private_remember ?? '30d';
        if ($remember !== $page->private_remember) {
            $changes['remember'] = ['from' => $page->private_remember, 'to' => $remember];
        }
        $page->private_remember = $remember;

        return $changes;
    }

    /** @param  array<string, mixed>  $changes */
    protected function recordPrivate(StatusPage $page, array $changes): void
    {
        // The feed, badges and widget need a key from the moment the page closes.
        if ($page->is_private && PrivatePages::key($page) === null) {
            PrivatePages::renewKey($page);
        }
        if ($changes !== []) {
            Audit::record('status_page.private_access', $page, $changes);
        }
    }

    protected function normaliseDomain(mixed $domain): ?string
    {
        if (! is_string($domain) || trim($domain) === '') {
            return null;
        }

        return strtolower(rtrim(trim($domain), '.'));
    }

    protected function lockDefaultPage(): void
    {
        StatusPage::query()->whereKey(StatusPage::defaultId())->lockForUpdate()->firstOrFail();
    }

    protected function ensureCapacity(License $license): void
    {
        abort_if($this->atCapacity($license), 403, 'This installation has reached its status page limit. Archive a page, or see Branding for plans with more pages.');
    }

    protected function atCapacity(License $license): bool
    {
        $limit = $license->statusPageLimit();

        return $limit !== null && StatusPage::query()->whereNull('archived_at')->count() >= $limit;
    }

    protected function assignableUsers()
    {
        return User::query()->where('role', UserRole::User)->orderBy('name')->get();
    }
}
