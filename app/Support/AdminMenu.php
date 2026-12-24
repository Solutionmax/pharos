<?php

namespace App\Support;

use App\Models\User;
use App\Services\OutsideWatch;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\Subscriptions;
use App\Services\TextChannel;
use App\Services\UpdateNotice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The sidebar as data: two groups ("This page" and "Installation"), each a list
 * of entries that are either a link or an expandable group of links.
 *
 * An entry exists only when the signed in user may open it. The same rules the
 * middleware enforces decide visibility here, so the menu never offers a screen
 * that answers with a 403. A group with no visible children disappears, and a
 * group left with a single child collapses into a plain link.
 *
 * Routes another branch adds (Maintenance, the split Integrations screens) are
 * guarded with Route::has(), so the menu works with or without them.
 */
class AdminMenu
{
    /**
     * @return array{page: list<array<string, mixed>>, installation: list<array<string, mixed>>}
     */
    public static function build(User $user, Request $request): array
    {
        $pageId = app(PageContext::class)->id();
        $current = preg_replace('/^page\./', '', (string) $request->route()?->getName());
        $tab = $request->query('tab') ?? $request->old('_tab');
        $settingsTab = is_string($tab) ? $tab : 'general';

        return [
            'page' => $user->canAccessPage($pageId) ? self::pageItems($user, $pageId, $current) : [],
            'installation' => $user->isAdmin() ? self::installationItems($current, $settingsTab) : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function pageItems(User $user, int $pageId, string $current): array
    {
        $edit = $user->canEditPage($pageId);
        $administer = $user->canAdministerPage($pageId);

        $integrations = array_values(array_filter([
            self::pageLink('Send out', 'admin.integrations.out', $current, ['admin.integrations.out*', 'admin.integrations']),
            self::pageLink('Bring in', 'admin.integrations.in', $current, ['admin.integrations.in', 'admin.integrations.in.*']),
            $administer ? self::pageLink('API tokens', 'admin.integrations.tokens', $current, ['admin.integrations.tokens', 'admin.integrations.tokens.*']) : null,
            self::pageLink('Delivery log', 'admin.integrations.log', $current, ['admin.integrations.log*']),
            $administer ? self::pageLink('Cachet import', 'admin.integrations.cachet', $current, ['admin.integrations.cachet*']) : null,
        ]));
        if ($integrations === []) {
            // Until the split screens exist, one Integrations screen covers all four.
            $integrations = [self::pageLink('Integrations', 'admin.integrations', $current, ['admin.integrations*'])];
        }

        return array_values(array_filter([
            self::pageLink('Overview', 'admin.overview', $current, ['admin.overview'], 'overview'),
            self::group('incidents', 'Incidents', 'incidents', [
                self::pageLink('Incidents', 'admin.incidents', $current, ['admin.incidents*']),
                self::pageLink('Maintenance', 'admin.maintenance', $current, ['admin.maintenance*']),
            ]),
            self::group('services', 'Services', 'services', [
                self::pageLink('Services', 'admin.groups', $current, ['admin.groups*']),
                self::pageLink('Components', 'admin.components', $current, ['admin.components*']),
                $administer ? self::pageLink('Probe locations', 'admin.locations', $current, ['admin.locations*']) : null,
            ]),
            self::pageLink('Reports', 'admin.reports', $current, ['admin.reports*'], 'report'),
            self::pageLink('Subscribers', 'admin.subscribers', $current, ['admin.subscribers*'], 'subscribers',
                Subscriptions::anyOn() || TextChannel::on() ? null : 'off'),
            self::group('appearance', 'Appearance', 'sliders', [
                $edit ? self::pageLink('Layout', 'admin.status-page', $current, ['admin.status-page*']) : null,
                $administer ? self::pageLink('Branding', 'admin.branding', $current, ['admin.branding*']) : null,
            ]),
            self::group('email', 'Email', 'mail', [
                $administer ? self::pageLink('Delivery', 'admin.mail.edit', $current, ['admin.mail.*']) : null,
                $administer ? self::pageLink('Templates', 'admin.mail-templates', $current, ['admin.mail-templates*']) : null,
            ]),
            self::group('integrations', 'Integrations & API', 'integrations', $integrations),
        ]));
    }

    /** @return list<array<string, mixed>> */
    private static function installationItems(string $current, string $settingsTab): array
    {
        $onSettings = Str::is('admin.settings*', $current);
        $settings = [];
        foreach (['general' => 'General', 'mail' => 'Central mail', 'sso' => 'Single sign on'] as $tab => $label) {
            $settings[] = [
                'label' => $label,
                'url' => route('admin.settings', ['tab' => $tab]),
                'active' => $onSettings && ($settingsTab === $tab || ($tab === 'general' && ! in_array($settingsTab, ['mail', 'sso'], true))),
            ];
        }

        // Required, recommended or available: the dot takes the colour of the level.
        $notice = app(UpdateNotice::class)->dot();
        $watch = app(OutsideWatch::class)->dot();

        return array_values(array_filter([
            self::link('Status pages', route('admin.pages.index'), Str::is('admin.pages.*', $current), 'pages'),
            self::link('Users', route('admin.users'), Str::is(['admin.users', 'admin.users.*'], $current), 'users'),
            self::group('settings', 'Settings', 'settings', $settings),
            Route::has('admin.system-monitoring') ? self::link('Scheduler and backups', route('admin.system-monitoring'), Str::is('admin.system-monitoring*', $current), 'recent') : null,
            self::link('Outside watch', route('admin.outside-watch'), Str::is('admin.outside-watch*', $current), 'watch',
                dot: $watch['label'] ?? null, dotLevel: $watch['level'] ?? null),
            self::link('Audit log', route('admin.audit'), Str::is('admin.audit*', $current), 'audit'),
            self::link('Updates', route('admin.updates'), Str::is('admin.updates*', $current), 'update',
                dot: $notice['label'] ?? null, dotLevel: $notice['level'] ?? null),
        ]));
    }

    /**
     * The same menu as six sections for the top bar: one tab per section, the
     * screens of the open section underneath. Pure, so it is tested without a request.
     *
     * @param  array{page: list<array<string, mixed>>, installation: list<array<string, mixed>>}  $menu
     * @return list<array{label: string, icon: string, url: string, active: bool, items: list<array{label: string, url: string, active: bool}>}>
     */
    public static function sections(array $menu): array
    {
        $page = collect($menu['page'])->keyBy('label');
        $screens = function (string $label, ?string $prefix = null) use ($page): array {
            $item = $page->get($label);
            if (! $item) {
                return [];
            }
            $children = $item['children'] ?: [$item];

            // "Delivery" and "Templates" exist under Email and under Incidents; in one row they need their family name.
            return array_map(fn (array $child) => [
                'label' => $prefix && $item['children'] ? $prefix.' '.mb_strtolower($child['label']) : $child['label'],
                'url' => $child['url'],
                'active' => $child['active'],
            ], $children);
        };
        // An installation group (Settings) stays one screen: its tabs live on that
        // screen, and the link follows the open tab so it never points away from it.
        $setup = array_map(fn (array $item) => [
            'label' => $item['label'],
            'url' => collect($item['children'])->firstWhere('active', true)['url'] ?? $item['url'],
            'active' => $item['active'],
        ], $menu['installation']);

        $sections = [
            ['label' => 'Overview', 'icon' => 'overview', 'items' => [...$screens('Overview'), ...$screens('Reports')]],
            ['label' => 'Services', 'icon' => 'services', 'items' => $screens('Services')],
            ['label' => 'Incidents', 'icon' => 'incidents', 'items' => $screens('Incidents')],
            ['label' => 'Audience', 'icon' => 'subscribers', 'items' => [...$screens('Subscribers'), ...$screens('Email', 'Email'), ...$screens('Integrations & API')]],
            ['label' => 'Appearance', 'icon' => 'sliders', 'items' => $screens('Appearance')],
            ['label' => 'Setup', 'icon' => 'settings', 'items' => $setup],
        ];

        return array_values(array_map(fn (array $section) => $section + [
            'url' => $section['items'][0]['url'],
            'active' => collect($section['items'])->contains('active', true),
        ], array_filter($sections, fn (array $section) => $section['items'] !== [])));
    }

    /** @param list<string> $patterns */
    private static function pageLink(string $label, string $route, string $current, array $patterns, ?string $icon = null, ?string $hint = null): ?array
    {
        if (! Route::has($route)) {
            return null;
        }

        return self::link($label, PageUrls::route($route), Str::is($patterns, $current), $icon, $hint);
    }

    private static function link(string $label, string $url, bool $active, ?string $icon = null, ?string $hint = null, ?string $dot = null, ?string $dotLevel = null): array
    {
        return compact('label', 'url', 'active', 'icon', 'hint', 'dot', 'dotLevel') + ['children' => []];
    }

    /** @param list<array<string, mixed>|null> $children */
    private static function group(string $key, string $label, string $icon, array $children): ?array
    {
        $children = array_values(array_filter($children));
        if ($children === []) {
            return null;
        }
        if (count($children) === 1) {
            // A group of one is a detour: show the only screen under the group's own name and icon.
            return ['label' => $label, 'icon' => $icon] + $children[0];
        }
        $active = collect($children)->contains('active', true);

        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'url' => $children[0]['url'],
            'active' => $active,
            'hint' => null,
            'dot' => null,
            'dotLevel' => null,
            'children' => $children,
        ];
    }
}
