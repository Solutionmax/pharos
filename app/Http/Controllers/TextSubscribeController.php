<?php

namespace App\Http\Controllers;

use App\Models\TextRecipient;
use App\Services\PageUrls;
use App\Services\PublicComponents;
use App\Services\SubscriberPreferences;
use App\Services\TextChannel;
use App\Services\TextSignUp;
use App\Support\EqualTime;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The public side of text messages. Every address here is closed (404) unless
 * texts are on, everyone may sign up and the page shows its subscribe button.
 * A number gets one answer, after one time, whatever is known about it.
 */
class TextSubscribeController extends Controller
{
    /** Minutes the "Choose services" link of a fresh sign up works. */
    private const LINK_MINUTES = 60;

    /** A number to send a code to; or another code, or another number, from the second step. */
    public function store(Request $request, TextSignUp $signUp): RedirectResponse
    {
        abort_unless(TextChannel::open(), 404);

        if ($request->input('do') === 'other') {
            $signUp->forget();

            return $this->back();
        }
        if ($request->input('do') === 'again') {
            EqualTime::run(fn () => $signUp->again((string) $request->ip()));

            return $this->back()->with('text_again', true);
        }

        $phone = $request->input('phone');
        $refusal = TextSignUp::refusal(is_string($phone) ? $phone : '');
        if ($refusal !== null) {
            return $this->back()->withErrors(['phone' => $refusal]);
        }
        try {
            $preferences = SubscriberPreferences::fromSignUp($request);
        } catch (ValidationException $e) {
            return $this->back()->withErrors($e->errors());
        }

        // A bot fills every field; it is asked for a code that was never sent.
        EqualTime::run(fn () => $signUp->start((string) PhoneNumber::normalize($phone), $preferences, (string) $request->ip(), ! $request->filled('website')));

        return $this->back();
    }

    public function confirm(Request $request, TextSignUp $signUp): RedirectResponse
    {
        abort_unless(TextChannel::open(), 404);

        $code = $request->input('text_code');
        $person = $signUp->confirm(is_string($code) ? (string) preg_replace('/\s+/', '', $code) : '');
        if ($person === null) {
            return $this->back()->withErrors(['text_code' => __('That code does not match. Check the last text.')]);
        }

        return $this->back()->with('text_done', [
            'number' => $person->masked(),
            // Whom an administrator added follows what the administrator chose.
            'services' => $person->isChosen() ? null : PageUrls::signedRoute('subscribe.text.services', ['textRecipient' => $person->id], now()->addMinutes(self::LINK_MINUTES)),
        ]);
    }

    public function services(Request $request, TextRecipient $textRecipient)
    {
        abort_unless(TextChannel::open() && ! $textRecipient->isChosen(), 404);

        return view('public.preferences', [
            'subscriber' => $textRecipient,
            'title' => __('Preferences'),
            'label' => $textRecipient->masked(),
            'leave' => null,
            'components' => PublicComponents::inPageOrder(PublicComponents::query()->with('group'))->get(),
            'action' => $request->getRequestUri(),
        ]);
    }

    public function updateServices(Request $request, TextRecipient $textRecipient): RedirectResponse
    {
        abort_unless(TextChannel::open() && ! $textRecipient->isChosen(), 404);
        TextSignUp::savePreferences($textRecipient, SubscriberPreferences::validate($request));

        return redirect()->to($request->getRequestUri())->with('saved', __('Preferences saved.'));
    }

    /** To the status page, with the window open on this channel. */
    private function back(): RedirectResponse
    {
        return redirect()->to(PageUrls::route('status'))->with('text_open', true);
    }
}
