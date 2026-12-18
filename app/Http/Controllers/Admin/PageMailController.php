<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TestMail;
use App\Models\User;
use App\Rules\PublicMailHost;
use App\Services\Audit;
use App\Services\Branding;
use App\Services\MailConfig;
use App\Services\PageContext;
use App\Services\PageUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class PageMailController extends Controller
{
    public function edit(MailConfig $mailConfig)
    {
        return view('admin.page-mail', [
            'mailPage' => app(PageContext::class)->page(),
            'mailForm' => $mailConfig->storedPage(),
            'effective' => $mailConfig->effectivePage(),
            'mailHasPassword' => $mailConfig->pageHasPassword(),
            'brandName' => app(Branding::class)->name(),
        ]);
    }

    public function update(Request $request, MailConfig $mailConfig): RedirectResponse
    {
        $trusted = $request->user()->isAdmin();
        $data = $request->validate([
            'mode' => ['required', Rule::in(['central', 'custom'])],
            'host' => [
                'nullable', 'required_if:mode,custom', 'string', 'max:255',
                // Only an installation administrator may point a page at an internal relay.
                Rule::when(! $trusted && $request->input('mode') === 'custom', [new PublicMailHost]),
            ],
            'port' => ['nullable', 'required_if:mode,custom', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(MailConfig::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1000'],
            'from_address' => ['nullable', 'required_if:mode,custom', 'email:rfc', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'reply_to' => ['nullable', 'email:rfc', 'max:254'],
        ]);

        $mailConfig->savePage($data, $trusted);
        Audit::record('page.mail_settings_saved', null, [
            'mode' => ['from' => '', 'to' => $data['mode']],
            'host' => ['from' => '', 'to' => (string) ($data['host'] ?? '')],
        ]);

        return redirect()->to(PageUrls::route('admin.mail.edit'))->with('status', 'Delivery settings saved.');
    }

    public function test(Request $request, MailConfig $mailConfig): RedirectResponse
    {
        $user = $request->user();

        // Checked again on every test: a name can move to a private address
        // after it was saved, and Send test must not become a probe.
        $problem = $this->hostProblem($user, $mailConfig);
        if ($problem !== null) {
            return redirect()->to(PageUrls::route('admin.mail.edit'))->withErrors(['mail' => $problem]);
        }

        try {
            $mailConfig->sendTo($user->email, new TestMail($user));
        } catch (\Throwable $e) {
            Log::warning('Page test e-mail failed', [
                'page' => app(PageContext::class)->id(),
                'type' => $e::class,
                'message' => $e->getMessage(),
            ]);

            // The reason only to an installation administrator, as under Settings › Mail:
            // to a page admin, "refused" against "timed out" would make this a port probe.
            return redirect()->to(PageUrls::route('admin.mail.edit'))
                ->withErrors(['mail' => $user->isAdmin()
                    ? __('Test email failed: :reason', ['reason' => $e->getMessage()])
                    : 'Test email failed. Check this page’s delivery settings and the server log.']);
        }

        Audit::record('page.mail_test', $user);

        return redirect()->to(PageUrls::route('admin.mail.edit'))
            ->with('status', __('Test email sent to :email.', ['email' => $user->email]));
    }

    /** Why this user may not send through the page's own SMTP host, or null. */
    protected function hostProblem(User $user, MailConfig $mailConfig): ?string
    {
        $stored = $mailConfig->storedPage();
        if ($user->isAdmin() || $stored['mode'] !== 'custom' || $mailConfig->pageHostTrusted()) {
            return null;
        }

        return PublicMailHost::problem($stored['host']);
    }
}
