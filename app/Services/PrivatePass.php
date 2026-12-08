<?php

namespace App\Services;

use App\Models\StatusPage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * What a visitor keeps after typing the password of a private page: one cookie
 * per host, holding a pass per page. A pass is the page id, when it was issued
 * and a MAC over both and the page's password hash, so a new password signs
 * every visitor out and a pass for one page never opens another.
 *
 * The cookie is signed here, not encrypted by Laravel (bootstrap/app.php leaves
 * it out of EncryptCookies): the feed, badges, widget, report downloads and the
 * API run without that middleware and must read the same value.
 */
class PrivatePass
{
    public const COOKIE = 'pharos_private';

    /**
     * How long a pass lasts, in minutes, per choice on the page form. "session"
     * is a cookie that ends with the browser; a browser that restores its tabs
     * keeps those, so the pass itself also ends after twelve hours.
     */
    public const REMEMBER = ['30d' => 43200, '1d' => 1440, 'session' => 720];

    /** Passes one cookie may hold; the oldest goes first. */
    private const MAX_PASSES = 20;

    /** A clock a little ahead of ours is no reason to refuse a pass. */
    private const SKEW_SECONDS = 60;

    public function has(Request $request, StatusPage $page): bool
    {
        $issued = $this->passes($request)[$page->getKey()] ?? null;

        return $issued !== null && $this->valid($page, $issued['at'], $issued['mac']);
    }

    /** The cookie with a fresh pass for this page, next to the valid passes for other pages. */
    public function issue(Request $request, StatusPage $page): Cookie
    {
        $passes = $this->others($request, $page->getKey());
        $now = now()->getTimestamp();
        $passes[$page->getKey()] = ['at' => $now, 'mac' => $this->mac($page, $now)];
        $passes = array_slice($passes, -self::MAX_PASSES, null, true);

        $remember = $page->private_remember;
        $minutes = count($passes) > 1 ? max(self::REMEMBER) : ($remember === 'session' ? 0 : self::minutes($page));

        return $this->cookie($request, $this->encode($passes), $minutes);
    }

    /** The cookie without the pass for this page; gone altogether when it held no other. */
    public function revoke(Request $request, StatusPage $page): Cookie
    {
        $passes = $this->others($request, $page->getKey());

        return $passes === []
            ? $this->cookie($request, '', -2628000)
            : $this->cookie($request, $this->encode($passes), max(self::REMEMBER));
    }

    public static function minutes(StatusPage $page): int
    {
        return self::REMEMBER[$page->private_remember] ?? self::REMEMBER['30d'];
    }

    /**
     * The passes for other pages that still hold, keyed by page id.
     *
     * @return array<int, array{at: int, mac: string}>
     */
    private function others(Request $request, int $pageId): array
    {
        $kept = [];
        foreach ($this->passes($request) as $id => $pass) {
            $page = $id === $pageId ? null : StatusPage::query()->find($id);
            if ($page !== null && $page->is_private && $this->valid($page, $pass['at'], $pass['mac'])) {
                $kept[$id] = $pass;
            }
        }

        return $kept;
    }

    /** @return array<int, array{at: int, mac: string}> */
    private function passes(Request $request): array
    {
        $raw = $request->cookies->get(self::COOKIE);
        if (! is_string($raw) || $raw === '' || strlen($raw) > 4096) {
            return [];
        }

        $passes = [];
        foreach (array_slice(explode('~', $raw), 0, self::MAX_PASSES) as $part) {
            if (preg_match('/^(\d{1,10})\.(\d{1,12})\.([a-f0-9]{40})$/', $part, $m) === 1) {
                $passes[(int) $m[1]] = ['at' => (int) $m[2], 'mac' => $m[3]];
            }
        }

        return $passes;
    }

    private function valid(StatusPage $page, int $at, string $mac): bool
    {
        $now = now()->getTimestamp();
        if ($at > $now + self::SKEW_SECONDS || $at + self::minutes($page) * 60 < $now) {
            return false;
        }

        $expected = $this->mac($page, $at);

        return $expected !== '' && hash_equals($expected, $mac);
    }

    /** Empty for a page without a password: nothing can match it. */
    private function mac(StatusPage $page, int $at): string
    {
        $hash = (string) $page->private_password;
        if ($hash === '') {
            return '';
        }

        return substr(hash_hmac('sha256', 'private-page|'.$page->getKey().'|'.$at.'|'.$hash, (string) config('app.key')), 0, 40);
    }

    /** @param  array<int, array{at: int, mac: string}>  $passes */
    private function encode(array $passes): string
    {
        return implode('~', array_map(fn (int $id, array $pass) => $id.'.'.$pass['at'].'.'.$pass['mac'], array_keys($passes), $passes));
    }

    private function cookie(Request $request, string $value, int $minutes): Cookie
    {
        $secure = (bool) config('session.secure') || $request->isSecure();

        return cookie(self::COOKIE, $value, $minutes, '/', null, $secure, true, false, 'lax');
    }
}
