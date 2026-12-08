<?php

namespace App\Services;

use App\Mail\PostmortemMail;
use App\Models\Incident;
use App\Models\PostmortemNotification;
use App\Models\Subscriber;

/**
 * The postmortem to subscribers, mail or webhook, in the same two halves as incident
 * mail: publishing with the tick queues one row per subscriber, pharos:notify sends them.
 */
class PostmortemNotifier
{
    /** Returns how many subscribers were queued. */
    public function queue(Incident $incident): int
    {
        $page = app(PageContext::class)->page();
        $channels = Subscriptions::channelsOn();
        if ($channels === [] || ! $page->is_published || $page->archived_at !== null || ! $this->deliverable($incident)) {
            return 0;
        }
        $queued = 0;
        $now = now();
        $pageId = app(PageContext::class)->id();

        Subscriber::active()->whereIn('channel', $channels)->where(fn ($q) => $q->where('all_services', true)
            ->orWhereHas('components', fn ($c) => $c->whereIn('components.id', $incident->components()->pluck('components.id')))
            ->when(! $incident->components()->exists(), fn ($q) => $q->orWhereRaw('1 = 1')))
            ->select('id')->chunkById(500, function ($subscribers) use ($incident, $now, $pageId, &$queued) {
                $queued += PostmortemNotification::insertOrIgnore($subscribers->map(fn ($s) => [
                    'status_page_id' => $pageId,
                    'subscriber_id' => $s->id,
                    'incident_id' => $incident->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        return $queued;
    }

    /** @return array{0: int, 1: int} sent, failed */
    public function sendPending(): array
    {
        $sent = 0;
        $failed = 0;
        $due = PostmortemNotification::withoutGlobalScope('status_page')->due(SubscriberNotifier::MAX_ATTEMPTS)
            ->orderBy('id')->limit(SubscriberNotifier::BATCH_SIZE)->get();

        foreach ($due as $row) {
            $ok = app(PageContext::class)->run($row->status_page_id, function () use ($row) {
                $owned = PostmortemNotification::with(['subscriber', 'incident.components'])->find($row->id);

                return $owned ? $this->send($owned) : false;
            });
            $ok ? $sent++ : $failed++;
        }

        return [$sent, $failed];
    }

    /** Public and published: a draft or an internal incident is nobody's mail. */
    protected function deliverable(?Incident $incident): bool
    {
        return $incident !== null && $incident->visibility === 'public' && $incident->postmortemPublished();
    }

    protected function send(PostmortemNotification $row): bool
    {
        $page = app(PageContext::class)->page();
        // Unsubscribed or taken back between queueing and sending: close the row rather than retry it.
        if (! $row->subscriber?->isActive() || ! $this->deliverable($row->incident) || ! $page->is_published || $page->archived_at !== null) {
            $row->forceFill(['attempts' => SubscriberNotifier::MAX_ATTEMPTS, 'error' => 'Skipped: postmortem is no longer deliverable'])->save();

            return false;
        }

        try {
            if ($row->subscriber->isWebhook()) {
                $webhooks = app(WebhookSubscriberDelivery::class);
                $webhooks->send($row->subscriber, $webhooks->postmortemPayload($row->incident, $row->subscriber));
            } else {
                app(MailConfig::class)->sendTo($row->subscriber->email, new PostmortemMail($row->incident, $row->subscriber));
            }
            $row->forceFill(['sent_at' => now(), 'error' => null, 'attempts' => $row->attempts + 1])->save();

            return true;
        } catch (\Throwable $e) {
            $row->forceFill(['attempts' => $row->attempts + 1, 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return false;
        }
    }
}
