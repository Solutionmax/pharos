<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TestMail;
use App\Models\BackupDestination;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\Branding;
use App\Services\Clock;
use App\Services\FallbackCopy;
use App\Services\InstallSettings;
use App\Services\MailConfig;
use App\Services\Registration;
use App\Services\Sso;
use App\Services\Subscriptions;
use App\Services\Updater;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * How this installation behaves: the time zone, mail and single sign-on. Admin
 * only. What the public page shows lives on the Status page screen instead.
 */
class SettingsController extends Controller
{
    /** The tabs, in order. ?tab= picks one; anything else is General. */
    public const TABS = ['general', 'mail', 'sso'];

    public function edit(Request $request, Sso $sso, MailConfig $mailConfig, Updater $updater, Registration $registration)
    {
        $mail = $mailConfig->effective();
        if ($this->tab($request) === 'general') {
            $registration->refresh();
        }

        return view('admin.settings', [
            'tab' => $this->tab($request),
            // The word beside each tab: its state, so you know before you open it.
            'tabs' => [
                'general' => Clock::installationTimezone(),
                'mail' => $mail['mailer'].($mail['mailer'] === 'smtp' && $mail['host'] !== '' ? ' via '.$mail['host'] : ''),
                'sso' => $sso->enabled() ? 'On' : 'Off',
            ],
            // The installation's zone, not the personal one this admin may be viewing in.
            'timezone' => Clock::installationTimezone(),
            'offset' => Clock::offsetLabel(Clock::installationTimezone()),
            'general' => InstallSettings::all(),
            'manifestHost' => $updater->manifestHost(),
            'sso' => $sso,
            'callbackUrl' => route('admin.sso.callback'),
            'mail' => $mail,
            'mailForm' => $mailConfig->stored(),
            'mailHasPassword' => $mailConfig->hasPassword(),
            'brandName' => app(Branding::class)->name(),
            'subscriptionsOn' => Subscriptions::enabled(),
            'fallbackOn' => FallbackCopy::enabled(),
            'fallback' => FallbackCopy::status(),
            'destinations' => BackupDestination::orderBy('name')->get(),
            'registration' => Registration::available() ? $registration->state() : null,
            'suggestedDomain' => Registration::suggestedDomain($request->getHost()),
        ]);
    }

    /**
     * Which tab to show: the query wins, then the _tab a form carried when its
     * validation failed — a redirect back drops the query but keeps old input.
     */
    protected function tab(Request $request): string
    {
        $tab = $request->query('tab') ?? $request->old('_tab');

        return in_array($tab, self::TABS, true) ? $tab : 'general';
    }

    /**
     * Stores the mail settings. The password is the one value never shown
     * again, so an empty box keeps what is there (MailConfig::save).
     */
    public function updateMail(Request $request, MailConfig $mailConfig)
    {
        $data = $request->validate([
            'mailer' => ['required', Rule::in(MailConfig::MAILERS)],
            // Empty falls back to MAIL_HOST and MAIL_PORT in .env (MailConfig::apply).
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'encryption' => ['nullable', Rule::in(MailConfig::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['nullable', 'email:rfc', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:120'],
        ]);

        $before = $mailConfig->stored();
        $mailConfig->save($data);
        $after = $mailConfig->stored();

        // What changed, minus the password: the diff only says *that* it changed.
        $changes = collect($after)
            ->filter(fn ($value, $field) => $value !== $before[$field])
            ->map(fn ($value, $field) => ['from' => $before[$field], 'to' => $value])
            ->all();

        if (filled($data['password'] ?? null)) {
            $changes['password'] = ['from' => '••••', 'to' => '••••'];
        }

        Audit::record('mail.settings_saved', null, $changes);

        return redirect()->route('admin.settings', ['tab' => 'mail'])->with('status', 'Mail settings saved.');
    }

    /**
     * Proves the mail settings end to end by mailing the person who pressed the
     * button. The exception text is shown as-is: "Connection refused" is the
     * answer they came for.
     */
    public function sendTestMail(Request $request)
    {
        $user = $request->user();

        try {
            // Rendered like every other mail: in the installation zone.
            Clock::withInstallationZone(fn () => Mail::to($user->email)->send(TestMail::central($user)));
        } catch (\Throwable $e) {
            return redirect()->route('admin.settings', ['tab' => 'mail'])
                ->withErrors(['mail' => __('Test email failed: :reason', ['reason' => $e->getMessage()])]);
        }

        Audit::record('mail.test', $user);

        return redirect()->route('admin.settings', ['tab' => 'mail'])->with('status', __('Test email sent to :email.', ['email' => $user->email]));
    }

    /**
     * The General tab: time zone, retention, the update check, the two
     * factor rule for administrators and the security contact in one save.
     * A checkbox is absent from the request when unticked, so it is read with
     * boolean(), not validated as required.
     */
    public function update(Request $request)
    {
        $data = $request->validate([
            'timezone' => ['required', Rule::in(\DateTimeZone::listIdentifiers())],
            'audit_days' => ['required', 'integer', 'between:7,3650'],
            'keep_backups' => ['required', 'integer', 'between:0,50'],
            'update_check' => ['sometimes', 'boolean'],
            'admin_two_factor' => ['sometimes', 'boolean'],
            'private_targets' => ['sometimes', 'boolean'],
            // security.txt wants a URI: mailto: for an address, and a link only over https.
            'security_contact' => ['bail', 'nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
                $email = filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
                $https = str_starts_with(strtolower($value), 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false;
                if (! $email && ! $https) {
                    $fail(__('The security contact must be an email address or a link that starts with https://.'));
                }
            }],
            'fallback_copy' => ['sometimes', 'boolean'],
            'fallback_destination' => [Rule::requiredIf($request->boolean('fallback_copy')), 'nullable', 'integer', Rule::exists('backup_destinations', 'id')],
        ], [
            'audit_days.*' => 'The audit log can be kept between 7 and 3650 days.',
            'keep_backups.*' => 'Backups kept must be a number from 0 (keep all) to 50.',
            'fallback_destination.*' => __('Choose a backup destination for the fallback copy.'),
        ]);

        $before = ['app.timezone' => Clock::installationTimezone()] + $this->keyed(InstallSettings::all()) + $this->fallbackKeyed();

        Setting::put('app.timezone', $data['timezone']);
        InstallSettings::save([
            'audit_days' => (int) $data['audit_days'],
            'keep_backups' => (int) $data['keep_backups'],
            'update_check' => $request->boolean('update_check'),
            'admin_two_factor' => $request->boolean('admin_two_factor'),
            'private_targets' => $request->boolean('private_targets'),
            'security_contact' => trim((string) ($data['security_contact'] ?? '')),
        ]);
        $this->saveFallback($request->boolean('fallback_copy'), isset($data['fallback_destination']) ? (int) $data['fallback_destination'] : null);

        $after = ['app.timezone' => Clock::installationTimezone()] + $this->keyed(InstallSettings::all()) + $this->fallbackKeyed();

        // Only what changed, by setting key: nothing on this tab is a secret.
        $changes = collect($after)
            ->filter(fn ($value, $key) => $value !== $before[$key])
            ->map(fn ($value, $key) => ['from' => $before[$key], 'to' => $value])
            ->all();

        if ($changes !== []) {
            Audit::record('settings.saved', null, $changes);
        }

        // The copy's destination gets no backups; when it is the only one, say so now.
        $onlyDestination = FallbackCopy::destination() !== null && BackupDestination::count() === 1;

        return redirect()->route('admin.settings')->with('status', $onlyDestination
            ? 'Settings saved. No backups go anywhere else: the fallback copy uses your only backup destination. Add another one under Scheduler and backups.'
            : 'Settings saved.');
    }

    /**
     * Form fields → setting keys, so the audit line names what was stored.
     *
     * @return array<string, int|bool|string>
     */
    protected function keyed(array $general): array
    {
        return [
            InstallSettings::AUDIT_DAYS => $general['audit_days'],
            InstallSettings::KEEP_BACKUPS => $general['keep_backups'],
            InstallSettings::UPDATE_CHECK => $general['update_check'],
            InstallSettings::ADMIN_TWO_FACTOR => $general['admin_two_factor'],
            InstallSettings::EDITOR_PRIVATE_TARGETS => $general['private_targets'],
            InstallSettings::SECURITY_CONTACT => $general['security_contact'],
        ];
    }

    /** @return array<string, bool|int|null> */
    protected function fallbackKeyed(): array
    {
        return [
            FallbackCopy::ENABLED => FallbackCopy::enabled(),
            FallbackCopy::DESTINATION => FallbackCopy::destination()?->getKey(),
        ];
    }

    /** Written only when it changes, so a save of the other groups leaves no trace here. */
    protected function saveFallback(bool $enabled, ?int $destination): void
    {
        if ($enabled !== FallbackCopy::enabled()) {
            Setting::put(FallbackCopy::ENABLED, $enabled ? '1' : '0');
        }
        if ($destination !== FallbackCopy::destination()?->getKey()) {
            Setting::put(FallbackCopy::DESTINATION, $destination === null ? null : (string) $destination);
        }
    }
}
