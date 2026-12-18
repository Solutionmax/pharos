<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\License;
use App\Services\Registration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** The optional registration, from the last step of the installer, the Overview and Settings. */
class RegistrationController extends Controller
{
    public function __construct(private Registration $registration) {}

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Registration::available(), 404);
        // The last step of the installer shows once, so it has to be told to show again.
        $back = $request->boolean('installing')
            ? redirect()->route('admin.install.done')->with('pharos.installed', true)
            : $this->toSettings();

        $input = ['registration_domain' => License::normaliseHost((string) $request->string('registration_domain')), 'registration_email' => trim((string) $request->string('registration_email'))];
        $validator = Validator::make($input, [
            'registration_domain' => ['required', 'max:253', fn (string $key, string $value, \Closure $fail) => Registration::isDomain($value) ?: $fail('Use the address your visitors open, such as status.example.com.')],
            'registration_email' => ['required', 'email', 'max:254'],
        ], attributes: ['registration_domain' => __('status page address'), 'registration_email' => __('email')]);
        $problems = $validator->fails() ? $validator : $this->registration->register($input['registration_domain'], $input['registration_email']);

        return $problems === null ? $back : $back->withInput()
            ->withErrors(is_string($problems) ? ['registration' => $problems] : $problems);
    }

    /** The same link once more, to the address it went to. */
    public function resend(): RedirectResponse
    {
        $state = $this->registration->state();
        abort_unless(Registration::available() && $state['status'] === 'waiting', 404);
        $problem = $this->registration->register($state['domain'], $state['email']);

        return $problem === null
            ? back()->with('status', __('We sent the link to :email again.', ['email' => $state['email']]))
            : $this->toSettings()->withErrors(['registration' => $problem]);
    }

    public function destroy(): RedirectResponse
    {
        abort_unless(Registration::available(), 404);

        return $this->registration->remove()
            ? $this->toSettings()->with('status', 'Registration removed. The address and the email are deleted on our side.')
            : $this->toSettings()->withErrors(['registration' => 'The registration could not be removed: our side did not answer. Try again later.']);
    }

    private function toSettings(): RedirectResponse
    {
        return redirect()->to(route('admin.settings', ['tab' => 'general']).'#registration');
    }
}
