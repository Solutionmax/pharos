<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\SubscribeConfirmMail;
use App\Models\Subscriber;
use App\Models\TextGroup;
use App\Models\TextRecipient;
use App\Services\Audit;
use App\Services\Clock;
use App\Services\MailConfig;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\Subscriptions;
use App\Services\TextBudget;
use App\Services\TextChannel;
use App\Services\WebhookSubscribers;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Who hears about incidents, by mail or by webhook. Open to every account:
 * subscribers are part of running the page, like incidents, not part of
 * installing it.
 */
class SubscriberController extends Controller
{
    /**
     * Webhook addresses are stored encrypted, so the database cannot search them: match
     * the host in PHP. Only the host, as on screen; the rest can carry the receiver's token.
     * ponytail: reads every webhook of the page, fine for hundreds; a host column if it grows.
     *
     * @return list<int>
     */
    private function webhooksOnHost(string $search): array
    {
        return Subscriber::query()->where('channel', 'webhook')->get(['id', 'channel', 'webhook_url'])
            ->filter(fn (Subscriber $s) => str_contains(mb_strtolower($s->label), mb_strtolower($search)))
            ->pluck('id')->values()->all();
    }

    public function index(Request $request)
    {
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';

        $subscribers = Subscriber::query()
            ->withMax('notifications', 'sent_at')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('email', 'like', '%'.$search.'%')
                ->orWhereIn('id', $this->webhooksOnHost($search))))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.subscribers', [
            'subscribers' => $subscribers,
            'search' => $search,
            'channels' => array_combine(array_keys(Subscriptions::CHANNELS), array_map(Subscriptions::on(...), array_keys(Subscriptions::CHANNELS))),
            'texts' => [
                'on' => TextChannel::on(),
                'available' => TextChannel::available(),
                'people' => TextRecipient::receiving()->count(),
                'kept' => TextRecipient::query()->exists() || TextGroup::query()->exists(),
                'used' => app(TextBudget::class)->used(),
                'limit' => TextChannel::limit(),
            ],
            'summary' => [
                'active' => Subscriber::active()->count(),
                'active_webhooks' => Subscriber::active()->where('channel', 'webhook')->count(),
                'pending' => Subscriber::pending()->count(),
                'unsubscribed' => Subscriber::whereNotNull('unsubscribed_at')->count(),
            ],
        ]);
    }

    /**
     * A channel's switch. Operational, like the rest of this screen: pausing mail is not installing.
     * A form from before channels existed sends no channel and means email.
     */
    public function toggle(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'channel' => ['sometimes', 'string', Rule::in(array_keys(Subscriptions::CHANNELS))],
        ]);
        $enabled = (bool) $data['enabled'];
        $channel = $data['channel'] ?? 'email';

        Subscriptions::set($enabled, $channel);
        $name = app(PageContext::class)->page()->name;

        $message = match ($channel) {
            'webhook' => $enabled
                ? 'Webhooks are on for :name: visitors can subscribe an address of their own system, and new updates are posted to it.'
                : 'Webhooks are off for :name: no new sign ups, nothing new posted. Existing addresses are kept, and unsubscribing still works.',
            default => $enabled
                ? 'Email is on for :name: visitors can subscribe on its status page and new updates are mailed.'
                : 'Email is off for :name: no sign ups by email, no new mail. Existing addresses are kept, and unsubscribing still works.',
        };

        return redirect()->to(PageUrls::route('admin.subscribers'))->with('status', __($message, ['name' => $name]));
    }

    /** Erasure on request, in one click: the row and its notification history go together. */
    public function destroy(Subscriber $subscriber)
    {
        Audit::record('subscriber.removed', $subscriber);
        $subscriber->delete();

        return redirect()->to(PageUrls::route('admin.subscribers'))
            ->with('status', __(':subscriber removed, along with their notification history.', ['subscriber' => $subscriber->label]));
    }

    public function resend(Subscriber $subscriber, WebhookSubscribers $webhooks)
    {
        if (! $subscriber->isPending()) {
            return redirect()->to(PageUrls::route('admin.subscribers'))
                ->withErrors(['resend' => __(':subscriber is already confirmed.', ['subscriber' => $subscriber->label])]);
        }

        // A webhook proves itself again with a new test call, carrying a new code and a new secret.
        if ($subscriber->isWebhook()) {
            if (! Subscriptions::on('webhook')) {
                return redirect()->to(PageUrls::route('admin.subscribers'))
                    ->withErrors(['resend' => __('Switch the webhook channel on first: no test call goes out while it is off.')]);
            }
            $webhooks->startConfirmation($subscriber);
            Audit::record('subscriber.confirmation_resent', $subscriber);

            return redirect()->to(PageUrls::route('admin.subscribers'))
                ->with('status', __('A new signed test call goes to :host within a minute.', ['host' => $subscriber->label]));
        }

        // Fresh token: the mail they lost stops working, the one they get now does.
        $subscriber->forceFill(['token' => Subscriber::freshToken()])->save();
        app(MailConfig::class)->sendTo($subscriber->email, new SubscribeConfirmMail($subscriber));
        Audit::record('subscriber.confirmation_resent', $subscriber);

        return redirect()->to(PageUrls::route('admin.subscribers'))
            ->with('status', __('Confirmation sent again to :email.', ['email' => $subscriber->email]));
    }

    /** Lets a paused webhook receive again, counting its failures from nought. */
    public function resume(Subscriber $subscriber, WebhookSubscribers $webhooks)
    {
        if (! $subscriber->isPaused()) {
            return redirect()->to(PageUrls::route('admin.subscribers'))
                ->withErrors(['resume' => __(':host is not paused.', ['host' => $subscriber->label])]);
        }

        $webhooks->resume($subscriber);
        Audit::record('subscriber.resumed', $subscriber);

        return redirect()->to(PageUrls::route('admin.subscribers'))
            ->with('status', __(':host receives updates again.', ['host' => $subscriber->label]));
    }

    /**
     * Active subscribers only: what a data portability request, or a move to another tool, needs.
     * Webhooks come in a file of their own, so the email file people import elsewhere stays as it was.
     */
    public function export(Request $request)
    {
        $channel = $request->query('channel') === 'webhook' ? 'webhook' : 'email';
        $name = 'pharos-'.($channel === 'webhook' ? 'webhook-subscribers' : 'subscribers').'-'.Clock::now()->format('Ymd-Hi').'.csv';
        $count = $channel === 'webhook'
            ? Subscriber::where('channel', 'webhook')->whereNotNull('verified_at')->whereNull('unsubscribed_at')->count()
            : Subscriber::active()->where('channel', 'email')->count();

        Audit::record('subscribers.exported', null, ['active' => ['from' => '', 'to' => (string) $count]] + ($channel === 'webhook' ? ['channel' => ['from' => '', 'to' => 'webhook']] : []));

        // The body streams after the request's middleware has finished, so the
        // zone of the person downloading is captured now. The header stays plain
        // "subscribed_at" (people import this file elsewhere); ISO 8601 carries the offset.
        $zone = Clock::timezone();

        return response()->streamDownload(fn () => Clock::withZone($zone, function () use ($channel) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel then reads the arrows and dashes as UTF-8
            if ($channel === 'webhook') {
                $this->writeWebhooks($out);
            } else {
                fputcsv($out, ['email', 'subscribed_at'], ',', '"', '');
                Subscriber::active()->where('channel', 'email')->chunkById(500, function ($rows) use ($out) {
                    foreach ($rows as $s) {
                        fputcsv($out, [Csv::cell((string) $s->email), $s->verified_at->toIso8601String()], ',', '"', '');
                    }
                });
            }

            fclose($out);
        }), $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Only the host of each webhook: the rest of the address can carry the receiver's token,
     * and this file gets passed around. Paused ones are listed too, with the moment they stopped.
     *
     * @param  resource  $out
     */
    private function writeWebhooks($out): void
    {
        fputcsv($out, ['host', 'status', 'paused_at', 'subscribed_at'], ',', '"', '');
        Subscriber::where('channel', 'webhook')->whereNotNull('verified_at')->whereNull('unsubscribed_at')
            ->chunkById(500, function ($rows) use ($out) {
                foreach ($rows as $s) {
                    $status = $s->isPaused() ? 'paused' : ($s->webhook_failures > 0 ? 'failing' : 'active');
                    fputcsv($out, [Csv::cell($s->label), $status, $s->paused_at?->toIso8601String() ?? '', $s->verified_at->toIso8601String()], ',', '"', '');
                }
            });
    }
}
