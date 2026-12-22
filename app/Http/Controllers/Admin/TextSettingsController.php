<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PageUrls;
use App\Services\TextChannel;
use App\Services\Twilio;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Setting text messages up for one page: for whom, from which Twilio account, and how many a month. */
class TextSettingsController extends Controller
{
    public function edit()
    {
        if (! $this->mayBeOn()) {
            return $this->toSubscribers();
        }

        return view('admin.texts.settings', [
            'on' => TextChannel::on(),
            'lapsed' => ! TextChannel::available(),
            'everyone' => TextChannel::everyone(),
            'sid' => TextChannel::sid(),
            'hasToken' => TextChannel::token() !== '',
            'from' => TextChannel::from(),
            'limit' => TextChannel::limit(),
            'countries' => implode(', ', TextChannel::countries()),
        ]);
    }

    /** Saves and switches on, after Twilio confirmed the account. Nothing is stored when it did not. */
    public function update(Request $request, Twilio $twilio): RedirectResponse
    {
        if (! $this->mayBeOn()) {
            return $this->toSubscribers();
        }

        $request->merge(['text_sid' => trim((string) $request->string('text_sid')), 'text_token' => trim((string) $request->string('text_token'))]);
        $data = $request->validate([
            'mode' => ['required', Rule::in(['some', 'all'])],
            'text_sid' => ['required', 'string', 'regex:'.Twilio::SID],
            'text_token' => [Rule::requiredIf(TextChannel::token() === ''), 'nullable', 'string', 'max:128'],
            'text_from' => ['required', 'string', 'max:32', fn ($attribute, $value, $fail) => PhoneNumber::normalize($value) !== null ?: $fail(__('Start with the country code, for example +31.'))],
            'text_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
            'text_countries' => ['nullable', 'string', 'max:255', fn ($attribute, $value, $fail) => TextChannel::parseCountries($value) !== null ?: $fail(__('Fill in country codes, with commas between them, for example +31, +32, +49.'))],
        ], [
            'text_sid.regex' => __('An Account SID starts with AC and has 34 characters.'),
            'text_token.required' => __('Fill in the auth token of this Twilio account.'),
        ]);

        $from = (string) PhoneNumber::normalize($data['text_from']);
        $token = (string) ($data['text_token'] ?? '');
        $problems = $twilio->problems($data['text_sid'], $token !== '' ? $token : TextChannel::token(), $from);
        if ($problems !== []) {
            return redirect()->to(PageUrls::route('admin.subscribers.texts.settings'))->withInput($request->except('text_token'))->withErrors($problems);
        }

        TextChannel::save([
            'mode' => $data['mode'], 'sid' => $data['text_sid'], 'token' => $token, 'from' => $from,
            'limit' => (int) $data['text_limit'], 'countries' => (string) ($data['text_countries'] ?? ''),
        ]);

        return redirect()->to(PageUrls::route('admin.subscribers.texts'));
    }

    public function off(): RedirectResponse
    {
        TextChannel::switchOff();

        return $this->toSubscribers();
    }

    /** Switching on takes an active key; what is on already stays in reach when the key ends. */
    private function mayBeOn(): bool
    {
        return TextChannel::available() || TextChannel::on();
    }

    private function toSubscribers(): RedirectResponse
    {
        return redirect()->to(PageUrls::route('admin.subscribers'));
    }
}
