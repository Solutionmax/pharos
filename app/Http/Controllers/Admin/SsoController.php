<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Services\PageUrls;
use App\Services\Sso;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * The trip to the identity provider and back. Nothing here creates accounts:
 * an address the provider vouches for either matches somebody who already has
 * one, or it does not get in. See docs/sso.md.
 */
class SsoController extends Controller
{
    public function __construct(protected Sso $sso) {}

    public function redirect(Request $request)
    {
        if (! $this->sso->enabled()) {
            return redirect()->route('admin.login');
        }

        try {
            $flow = $this->sso->begin($this->callbackUrl());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('admin.login')
                ->withErrors(['email' => __('Could not reach :provider. Sign in with your password instead.', ['provider' => $this->sso->providerName()])]);
        }

        // The three values that tie the answer to this request, and nothing else:
        // no row to clean up, and a restart cannot strand a half-finished sign-in.
        $request->session()->put('sso.state', $flow['state']);
        $request->session()->put('sso.nonce', $flow['nonce']);
        $request->session()->put('sso.verifier', $flow['verifier']);

        return redirect()->away($flow['url']);
    }

    public function callback(Request $request)
    {
        if (! $this->sso->enabled()) {
            return redirect()->route('admin.login');
        }

        $state = $request->session()->pull('sso.state');
        $nonce = $request->session()->pull('sso.nonce');
        $verifier = $request->session()->pull('sso.verifier');

        if (! $state || ! $nonce || ! $verifier || ! hash_equals($state, (string) $request->query('state'))) {
            return $this->refuse('the sign in did not match the one that was started');
        }

        if (! is_string($code = $request->query('code'))) {
            return $this->refuse('the provider sent no authorization code');
        }

        try {
            $claims = $this->sso->claims($code, $verifier, $nonce, $this->callbackUrl());
        } catch (\Throwable $e) {
            return $this->refuse($e->getMessage());
        }

        $user = User::where('email', $claims['email'])->first();

        if (! $user) {
            return $this->refuse(__('no account here uses :email', ['email' => $claims['email']]));
        }

        // Somebody who switched two-factor on keeps it, whatever door they came
        // through: a second door that skips the gate makes the gate decorative.
        if ($user->hasTwoFactor()) {
            $request->session()->put(TwoFactorController::PENDING, $user->id);
            $request->session()->put(TwoFactorController::REMEMBER, false);

            return redirect()->route('admin.two-factor');
        }

        Auth::login($user);
        $request->session()->regenerate();
        Audit::record('sso.login');

        return redirect()->intended(PageUrls::landing(auth()->user()));
    }

    // ---------- administration (the form sits on the Settings screen) ----------

    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'provider_name' => ['nullable', 'string', 'max:60'],
            'issuer' => ['nullable', 'url:https', 'max:255'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'internal_hosts' => ['nullable', 'string', 'max:500'],
        ]);

        $issuer = rtrim($data['issuer'] ?? '', '/');
        $enabling = (bool) ($data['enabled'] ?? false);

        // The reachability test runs before anything else is written: a provider that
        // cannot be reached must not leave a half-typed issuer, client id and secret
        // saved behind a switch that stayed off.
        if ($enabling) {
            // The one thing that has to be live for the test is the SSRF allowlist —
            // an internal provider the admin just vouched for would otherwise be
            // refused by the guard on this very check. It is an explicit allowlist,
            // harmless to keep, so it is the single field that may outlive a failed try.
            Setting::put('sso.internal_hosts', $data['internal_hosts'] ?? '');
            Cache::forget('sso.discovery.'.md5($issuer));

            try {
                $this->sso->discover($issuer);
            } catch (\Throwable $e) {
                // Off, but nothing else written: a broken switch-on leaves neither an
                // "on" it cannot honour nor a half-typed issuer and secret behind it.
                Setting::put('sso.enabled', '0');

                // Back to the sso tab by name: back() would drop the ?tab= when the link carried a hash.
                return redirect()->route('admin.settings', ['tab' => 'sso'])
                    ->withErrors(['issuer' => $e->getMessage()])->withInput();
            }
        }

        Setting::put('sso.provider_name', $data['provider_name'] ?? '');
        Setting::put('sso.issuer', $issuer);
        Setting::put('sso.client_id', $data['client_id'] ?? '');
        Setting::put('sso.internal_hosts', $data['internal_hosts'] ?? '');

        // An empty box means "leave it alone", not "wipe it": the secret is never
        // rendered back into the form, so submitting the form would clear it.
        if (filled($data['client_secret'] ?? null)) {
            // Encrypted at rest, like the mail password: a database dump must not hand out the provider secret.
            Setting::put('sso.client_secret', Crypt::encryptString($data['client_secret']));
        }

        Cache::forget('sso.discovery.'.md5($issuer));
        Setting::put('sso.enabled', $enabling ? '1' : '0');

        return redirect()->route('admin.settings', ['tab' => 'sso'])
            ->with('status', $enabling
                ? 'Single sign on is on. Try it in a private window before you rely on it.'
                : 'Single sign on is off.');
    }

    protected function refuse(string $reason)
    {
        Audit::recordAs($this->sso->providerName(), 'sso.rejected');

        return redirect()->route('admin.login')->withErrors([
            'email' => __('Signing in through :provider did not work: :reason.', ['provider' => $this->sso->providerName(), 'reason' => $reason]),
        ]);
    }

    protected function callbackUrl(): string
    {
        return route('admin.sso.callback');
    }
}
