<?php

namespace App\Http\Controllers;

use App\Mail\SubscribeConfirmMail;
use App\Models\Subscriber;
use App\Services\MailConfig;
use App\Services\PageUrls;
use App\Services\PublicComponents;
use App\Services\SubscribeLimits;
use App\Services\SubscriberPreferences;
use App\Services\Subscriptions;
use App\Services\TextChannel;
use App\Services\WebhookSubscribers;
use App\Support\EqualTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The public side of subscriptions. Every answer to the sign-up form is the
 * same sentence, after the same time, whatever the address already is and
 * whether its mail limit was reached, so the form cannot be used to find out
 * who subscribed. A webhook has a sentence of its own, the same for every
 * webhook address.
 */
class SubscribeController extends Controller
{
    public const REPLY = 'If that address is new, a confirmation is on its way.';

    public const WEBHOOK_REPLY = 'If that address is new, a signed test call goes to it within a minute. Answer it with the code it carries.';

    /**
     * A CSRF token for the sign-up form. The page around it is cached and has
     * no session, so the form fetches one when it opens; asking starts the session.
     */
    public function token(Request $request): JsonResponse
    {
        abort_unless(Subscriptions::anyOn() || TextChannel::open(), 404);

        return response()->json(['token' => $request->session()->token()]);
    }

    public function store(Request $request)
    {
        // A form from before channels sends none: that is email.
        $channel = $request->input('channel', 'email');

        // Switched off in the admin: the form is not on the page, so a POST here
        // is a stale tab or a script. 404, like the confirm link below.
        abort_unless(is_string($channel) && isset(Subscriptions::CHANNELS[$channel]) && Subscriptions::on($channel), 404);

        // A bot fills every field; a person never sees this one.
        if ($request->filled('website')) {
            return $this->reply($channel);
        }

        if ($channel === 'webhook') {
            return $this->storeWebhook($request);
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
        ]);

        $preferences = SubscriberPreferences::fromSignUp($request);

        $email = mb_strtolower(trim($data['email']));

        // New, pending, confirmed or over its limit: each takes its own path
        // below, and none of them may show in how long the answer takes.
        return EqualTime::run(fn () => $this->signUp($request, $email, $preferences));
    }

    /** Same rules as an address: one answer, one time, and nothing called from this request. */
    protected function storeWebhook(Request $request)
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:'.WebhookSubscribers::MAX_URL, 'url:https'],
        ], ['url.url' => __('Use an https address.')]);

        $preferences = SubscriberPreferences::fromSignUp($request);

        EqualTime::run(fn () => app(WebhookSubscribers::class)->signUp($data['url'], $preferences, (string) $request->ip()));

        return $this->reply('webhook');
    }

    /** @param  array<string, mixed>  $preferences */
    protected function signUp(Request $request, string $email, array $preferences)
    {
        $subscriber = Subscriber::where('email', $email)->first();

        // Already confirmed and still in: nothing to send, and saying so would
        // confirm the address exists.
        if ($subscriber?->isActive()) {
            return $this->reply();
        }

        // Over the limit for this address or this page: the same answer and no
        // mail. No new token either, so the link in the mail already sent works.
        if (! SubscribeLimits::reserve($email)) {
            return $this->reply();
        }

        // A new token voids the link in any earlier confirmation mail.
        $subscriber = Subscriber::updateOrCreate(['email' => $email], [
            'token' => Subscriber::freshToken(),
            'created_ip' => $subscriber->created_ip ?? $request->ip(),
        ]);

        SubscriberPreferences::save($subscriber, $preferences);

        try {
            app(MailConfig::class)->sendTo($subscriber->email, new SubscribeConfirmMail($subscriber));
        } catch (\Throwable $e) {
            // Nothing went out, so nothing counts against the address.
            SubscribeLimits::release($email);

            // A host that cannot send (no SMTP host yet, wrong password, port closed) is the
            // operator's problem, not the visitor's: say so plainly and leave the details in the log.
            Log::error('Subscribe confirmation mail failed', ['email' => $subscriber->email, 'error' => $e->getMessage()]);

            return redirect()->to(PageUrls::route('status'))
                ->withInput()
                ->withErrors(['email' => 'The confirmation email could not be sent right now. Please try again later.']);
        }

        return $this->reply();
    }

    public function confirm(Request $request, Subscriber $subscriber)
    {
        abort_unless(Subscriptions::enabled(), 404);
        // A webhook proves itself with the code in its test call, never with a link.
        abort_if($subscriber->isWebhook(), 404);
        $this->guardToken($request, $subscriber);

        // A link from before they left stays good for the rest of its day, and mail scanners open
        // it again: only one made after the unsubscribe brings them back.
        $made = (int) $request->query('expires') - Subscriber::CONFIRM_HOURS * 3600;
        if ($subscriber->unsubscribed_at?->getTimestamp() > $made) {
            return $this->page('unsubscribed', $subscriber);
        }

        // Idempotent: mail scanners open links before the reader does, and a
        // second click must not undo or repeat anything.
        if (! $subscriber->isActive()) {
            $subscriber->forceFill([
                'verified_at' => $subscriber->verified_at ?? now(),
                'unsubscribed_at' => null,
            ])->save();
        }

        return $this->page('subscribed', $subscriber);
    }

    /**
     * GET from the mail footer: only a question. Mail security scanners open
     * every link in a mail, and one of them must not be able to unsubscribe
     * the reader. The button posts back to this same signed URL.
     */
    public function confirmUnsubscribe(Request $request, Subscriber $subscriber)
    {
        $this->guardToken($request, $subscriber);

        if ($subscriber->unsubscribed_at !== null) {
            return $this->page('unsubscribed', $subscriber);
        }

        return $this->page('confirm-unsubscribe', $subscriber, ['action' => $request->getRequestUri()]);
    }

    /**
     * POST from the confirmation button, or from a mail client's own one click
     * button (RFC 8058, List-Unsubscribe-Post). Not behind the master switch:
     * the mails already sent carry this link, and leaving must work whatever
     * the admin has done since.
     */
    public function unsubscribe(Request $request, Subscriber $subscriber)
    {
        $this->guardToken($request, $subscriber);

        if ($subscriber->unsubscribed_at === null) {
            $subscriber->forceFill(['unsubscribed_at' => now()])->save();
        }

        return $this->page('unsubscribed', $subscriber);
    }

    public function preferences(Request $request, Subscriber $subscriber)
    {
        $this->guardToken($request, $subscriber);

        return view('public.preferences', ['subscriber' => $subscriber, 'title' => $subscriber->isWebhook() ? __('Preferences') : __('Email preferences'), 'label' => $subscriber->label, 'leave' => $subscriber->unsubscribeUrl(), 'components' => PublicComponents::inPageOrder(PublicComponents::query()->with('group'))->get(), 'action' => $request->getRequestUri()]);
    }

    public function updatePreferences(Request $request, Subscriber $subscriber)
    {
        $this->guardToken($request, $subscriber);
        SubscriberPreferences::save($subscriber, SubscriberPreferences::validate($request));

        return redirect()->to($subscriber->preferencesUrl())->with('saved', __('Preferences saved.'));
    }

    /** The signature proves the URL is ours; the token proves it is the *current* one. */
    protected function guardToken(Request $request, Subscriber $subscriber): void
    {
        abort_unless(hash_equals($subscriber->token, (string) $request->query('token')), 403);
    }

    protected function reply(string $channel = 'email')
    {
        return redirect()->to(PageUrls::route('status'))->with('subscribed', $channel === 'webhook' ? __(self::WEBHOOK_REPLY) : self::REPLY);
    }

    /** @param array<string, mixed> $extra */
    protected function page(string $outcome, Subscriber $subscriber, array $extra = [])
    {
        return view('public.subscribe-result', [
            'outcome' => $outcome,
            'subscriber' => $subscriber,
        ] + $extra);
    }
}
