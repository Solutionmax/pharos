<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\Subscriber;
use App\Services\PageContext;
use App\Services\PrivatePages;
use App\Services\PrivatePass;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The visitor's side of a private page: the lock screen, the password, signing
 * out, and the link in a subscriber's mail. The lock itself is PrivatePages.
 */
class PrivatePageController extends Controller
{
    /** Failed passwords per address and page: a short password is worth guessing. */
    public const MAX_PER_IP = 5;

    public const DECAY_IP_SECONDS = 300;

    /**
     * Failed passwords per page from everywhere, so many addresses cannot guess
     * together. Visitors who are already in keep their pass when it is reached.
     */
    public const MAX_PER_PAGE = 100;

    public const DECAY_PAGE_SECONDS = 3600;

    public function __construct(private PrivatePages $private, private PrivatePass $pass) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $page = app(PageContext::class)->page();
        if (! $page->is_private) {
            return redirect()->to($this->private->path($request, 'status'));
        }

        return response()->view('public.private', [
            'inside' => $this->pass->has($request, $page),
            'to' => $this->private->target($request),
            'action' => url($this->private->path($request, 'private.access')),
            'home' => url($this->private->path($request, 'status')),
        ]);
    }

    public function unlock(Request $request): RedirectResponse
    {
        $page = app(PageContext::class)->page();
        if (! $page->is_private) {
            return redirect()->to($this->private->path($request, 'status'));
        }

        $to = $this->private->target($request);
        $password = $request->input('password');
        if (! is_string($password) || $password === '' || strlen($password) > 255) {
            return $this->refuse($request, $to, __('Enter the password.'));
        }

        $address = 'private-page:'.$page->id.':'.$request->ip();
        $everyone = 'private-page:'.$page->id;
        foreach ([$address => self::MAX_PER_IP, $everyone => self::MAX_PER_PAGE] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return $this->refuse($request, $to, __('Too many attempts. Try again in :minutes minutes.', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)]));
            }
        }

        if (! Hash::check($password, (string) $page->private_password)) {
            RateLimiter::hit($address, self::DECAY_IP_SECONDS);
            RateLimiter::hit($everyone, self::DECAY_PAGE_SECONDS);

            return $this->refuse($request, $to, __('That password does not open this page.'));
        }

        // Only this address: getting in must not wipe what others piled up.
        RateLimiter::clear($address);

        return redirect()->to($to)->withCookie($this->pass->issue($request, $page));
    }

    public function leave(Request $request): RedirectResponse
    {
        $page = app(PageContext::class)->page();
        $door = redirect()->to($this->private->path($request, $page->is_private ? 'private.access' : 'status'));

        return $door->withCookie($this->pass->revoke($request, $page))
            ->with('status', __('Signed out. This browser needs the password again.'));
    }

    /**
     * The link in a subscriber's mail. The signature proves it is ours, the
     * token that it is the current one; a subscriber who left has no way in
     * through an old mail.
     */
    public function open(Request $request, Subscriber $subscriber): RedirectResponse
    {
        abort_unless(hash_equals((string) $subscriber->token, (string) $request->query('token')) && $subscriber->isActive(), 404);

        $page = app(PageContext::class)->page();
        $id = $request->query('incident');
        $incident = is_string($id) && ctype_digit($id) ? Incident::public()->find((int) $id) : null;
        $response = redirect()->to($incident
            ? $this->private->path($request, 'public.incident', ['incident' => $incident->id])
            : $this->private->path($request, 'status'));

        return $page->is_private ? $response->withCookie($this->pass->issue($request, $page)) : $response;
    }

    private function refuse(Request $request, string $to, string $message): RedirectResponse
    {
        $door = $this->private->path($request, 'private.access', $to === $this->private->path($request, 'status') ? [] : ['to' => $to]);

        return redirect()->to($door)->withErrors(['password' => $message]);
    }
}
