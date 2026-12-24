<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RecoveryCode;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Services\Branding;
use App\Services\Localization;
use App\Services\Notes;
use App\Services\SignInStatus;
use App\Services\Totp;
use App\Services\TotpQr;
use App\Services\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Your own account: name, email, password and the second factor. Everything here
 * is about the person signed in, never about somebody else's account.
 */
class ProfileController extends Controller
{
    public function __construct(protected Totp $totp) {}

    public function show(Request $request, UserSessions $sessions)
    {
        $user = $request->user();
        $current = $request->session()->getId();

        return view('admin.profile', [
            'user' => $user,
            'loginLayout' => $user->isAdmin() ? SignInStatus::layout() : null,
            'sessions' => $sessions->forUser($user, $current),
            'sessionsKnown' => UserSessions::available(),
            'thisDevice' => UserSessions::describe((string) $request->userAgent()),
            'pageCount' => $user->isAdmin() ? null : $user->statusPages()->whereNull('archived_at')->count(),
            // Present only between "start setting up" and confirming a code.
            'pendingSecret' => $user->totp_secret && ! $user->hasTwoFactor() ? $user->totp_secret : null,
            'otpauthUri' => $otpauthUri = $user->totp_secret && ! $user->hasTwoFactor()
                ? $this->totp->uri($user->totp_secret, $user->email, app(Branding::class)->name())
                : null,
            'qrSvg' => $otpauthUri !== null ? TotpQr::svg($otpauthUri) : null,
            'recoveryText' => self::recoveryText($request->session()->get('recovery_codes'), $user->email),
            'recoveryLeft' => $user->hasTwoFactor() ? $user->recoveryCodes()->whereNull('used_at')->count() : 0,
            'hiddenNotes' => count($user->dismissed_notes ?? []),
            'hiddenByPage' => Notes::hiddenByPage($user->dismissed_notes ?? []),
        ]);
    }

    /** "Got it" on a note. The script answers with fetch; without it the form posts and comes back. */
    /**
     * The recovery codes as the text that is copied, downloaded or printed: one code per
     * line, with what they are for. Null when this response does not show them.
     */
    private static function recoveryText(mixed $codes, string $email): ?string
    {
        if (! is_array($codes) || $codes === []) {
            return null;
        }
        $brand = app(Branding::class)->name();

        return __('Recovery codes for :email at :brand (:url)', ['email' => $email, 'brand' => $brand, 'url' => url('/admin')])."\n"
            .__('Made :date. Each code signs you in once.', ['date' => now()->toDateString()])."\n\n"
            .implode("\n", array_map('strval', $codes))."\n";
    }

    public function dismissNote(Request $request, string $id)
    {
        $request->user()->dismissNote($id);

        return $request->expectsJson() ? response()->noContent() : back();
    }

    public function restoreNote(Request $request, string $id)
    {
        $request->user()->restoreNote($id);

        return back()->with('status', 'That note is back.');
    }

    public function restoreNotes(Request $request)
    {
        $request->user()->restoreNotes();

        return back()->with('status', 'All notes are back.');
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user)],
            // The address signs in and receives a new password: an open session alone must not move it.
            'details_password' => Rule::when($request->input('email') !== $user->email, ['required', 'current_password']),
        ], ['details_password.required' => 'Enter your current password to change your email address.']);

        $user->update(['name' => $data['name'], 'email' => $data['email']]);

        return redirect()->route('admin.profile')->with('status', 'Your details have been saved.');
    }

    /**
     * Display preferences for this account only. The theme applies to the admin;
     * the status pages keep the theme their own settings choose.
     */
    public function updatePreferences(Request $request)
    {
        $data = $request->validate([
            'theme' => ['required', Rule::in(User::THEMES)],
            'locale' => ['sometimes', 'string', Rule::in(array_keys(Localization::LANGUAGES))],
            // Empty means the installation default. Only zones PHP knows, so a
            // stored value can never break a page.
            'timezone' => ['sometimes', 'nullable', 'string', Rule::in(\DateTimeZone::listIdentifiers())],
            'nav_layout' => ['sometimes', 'string', Rule::in(User::NAV_LAYOUTS)],
            // The sign in page comes before anyone is known, so it is one choice for the
            // whole installation. Only an admin gets the rule; for anyone else the field never reaches $data.
            ...($request->user()->isAdmin()
                ? ['login_layout' => ['sometimes', 'required', Rule::in(SignInStatus::LAYOUTS)]]
                : []),
        ], ['timezone.in' => 'Choose a time zone from the list.']);

        $changes = ['theme' => $data['theme']];
        if (isset($data['locale'])) {
            $changes['locale'] = $data['locale'];
        }
        if (isset($data['nav_layout'])) {
            $changes['nav_layout'] = $data['nav_layout'];
        }
        if ($request->has('timezone')) {
            $changes['timezone'] = $data['timezone'] ?? null;
        }
        $request->user()->forceFill($changes)->save();
        if (isset($data['login_layout'])) {
            Setting::put(SignInStatus::SETTING, $data['login_layout']);
        }

        return redirect()->route('admin.profile')
            ->with('status', 'Your preferences have been saved.')
            ->with('theme_saved', true);
    }

    /** Hands out a secret. Nothing changes for signing in until a code confirms it. */
    public function startTwoFactor(Request $request)
    {
        $user = $request->user();

        if ($user->hasTwoFactor()) {
            return back()->withErrors(['code' => 'Two factor authentication is already on.']);
        }

        $user->forceFill(['totp_secret' => $this->totp->secret(), 'totp_last_step' => null])->save();

        return redirect()->route('admin.profile')
            ->with('status', 'Add the key to your authenticator app, then enter a code to switch it on.');
    }

    public function confirmTwoFactor(Request $request)
    {
        $user = $request->user();
        $request->validate(['code' => ['required', 'string']]);

        if (! $user->totp_secret || $user->hasTwoFactor()) {
            return back()->withErrors(['code' => 'Start the setup first.']);
        }

        $step = $this->totp->verify($user->totp_secret, $request->input('code'), $user->totp_last_step);

        if ($step === null) {
            return back()->withErrors(['code' => 'That code did not match. Check your phone clock and try the next one.']);
        }

        $user->forceFill(['totp_confirmed_at' => now(), 'totp_last_step' => $step, 'require_two_factor' => false])->save();
        Audit::record('2fa.enabled', $user);

        // Shown once, on the next screen, and never recoverable afterwards.
        return redirect()->route('admin.profile')
            ->with('recovery_codes', RecoveryCode::replaceFor($user))
            ->with('status', 'Two factor authentication is on.');
    }

    public function disableTwoFactor(Request $request)
    {
        $user = $request->user();
        $request->validate(['current_password' => ['required', 'current_password']]);

        $user->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null])->save();
        $user->recoveryCodes()->delete();
        Audit::record('2fa.disabled', $user);

        return redirect()->route('admin.profile')->with('status', 'Two factor authentication is off.');
    }

    public function regenerateRecoveryCodes(Request $request)
    {
        $user = $request->user();
        $request->validate(['current_password' => ['required', 'current_password']]);

        abort_unless($user->hasTwoFactor(), 403);

        return redirect()->route('admin.profile')
            ->with('recovery_codes', RecoveryCode::replaceFor($user))
            ->with('status', 'New recovery codes. The old ones no longer work.');
    }

    /** Kept here rather than on UserController: it is your account, not the list. */
    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);

        $request->user()->update(['password' => Hash::make($data['password'])]);
        Auth::logoutOtherDevices($data['password']);

        return redirect()->route('admin.profile')
            ->with('status', 'Your password has been changed. Any other session on your account was signed out.');
    }
}
