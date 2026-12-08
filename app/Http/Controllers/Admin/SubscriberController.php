<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\SubscribeConfirmMail;
use App\Models\Subscriber;
use App\Services\Audit;
use App\Services\Clock;
use App\Services\MailConfig;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\Subscriptions;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Who gets incident mail. Open to every account: subscribers are part of
 * running the page, like incidents, not part of installing it.
 */
class SubscriberController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q'));

        $subscribers = Subscriber::query()
            ->withMax('notifications', 'sent_at')
            ->when($search !== '', fn ($q) => $q->where('email', 'like', '%'.$search.'%'))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.subscribers', [
            'subscribers' => $subscribers,
            'search' => $search,
            'channels' => array_combine(array_keys(Subscriptions::CHANNELS), array_map(Subscriptions::on(...), array_keys(Subscriptions::CHANNELS))),
            'summary' => [
                'active' => Subscriber::active()->count(),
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
            ->with('status', "{$subscriber->email} removed, along with their notification history.");
    }

    public function resend(Subscriber $subscriber)
    {
        if (! $subscriber->isPending()) {
            return redirect()->to(PageUrls::route('admin.subscribers'))
                ->withErrors(['resend' => "{$subscriber->email} is already confirmed."]);
        }

        // Fresh token: the mail they lost stops working, the one they get now does.
        $subscriber->forceFill(['token' => Subscriber::freshToken()])->save();
        app(MailConfig::class)->sendTo($subscriber->email, new SubscribeConfirmMail($subscriber));
        Audit::record('subscriber.confirmation_resent', $subscriber);

        return redirect()->to(PageUrls::route('admin.subscribers'))
            ->with('status', "Confirmation sent again to {$subscriber->email}.");
    }

    /** Active addresses only: what a data-portability request, or a move to another tool, needs. */
    public function export()
    {
        $name = 'pharos-subscribers-'.Clock::now()->format('Ymd-Hi').'.csv';
        $count = Subscriber::active()->count();

        Audit::record('subscribers.exported', null, ['active' => ['from' => '', 'to' => (string) $count]]);

        // The body streams after the request's middleware has finished, so the
        // zone of the person downloading is captured now. The header stays plain
        // "subscribed_at" (people import this file elsewhere); ISO 8601 carries the offset.
        $zone = Clock::timezone();

        return response()->streamDownload(fn () => Clock::withZone($zone, function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel then reads the arrows and dashes as UTF-8
            fputcsv($out, ['email', 'subscribed_at'], ',', '"', '');

            Subscriber::active()->chunkById(500, function ($rows) use ($out) {
                foreach ($rows as $s) {
                    fputcsv($out, [Csv::cell($s->email), $s->verified_at->toIso8601String()], ',', '"', '');
                }
            });

            fclose($out);
        }), $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
