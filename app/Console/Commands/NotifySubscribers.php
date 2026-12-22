<?php

namespace App\Console\Commands;

use App\Services\MaintenanceNotifier;
use App\Services\PostmortemNotifier;
use App\Services\SubscriberNotifier;
use App\Services\TextNotifier;
use App\Services\WebhookSubscribers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NotifySubscribers extends Command
{
    protected $signature = 'pharos:notify';

    protected $description = 'Send queued incident emails, webhook posts and texts to subscribers, make webhook test calls and forget stale sign ups';

    public function handle(SubscriberNotifier $notifier, MaintenanceNotifier $maintenance, PostmortemNotifier $postmortems, WebhookSubscribers $webhooks, TextNotifier $texts): int
    {
        // Same guard as pharos:check: two senders on one outbox means one
        // person gets the same mail twice.
        $lock = Cache::lock('pharos:notify', 300);

        if (! $lock->get()) {
            $this->warn('Another notify run is still going; skipped.');

            return self::SUCCESS;
        }

        try {
            [$confirmed, $unconfirmed] = $webhooks->confirmDue();
            [$sent, $failed] = $notifier->sendPending();
            [$announced, $announceFailed] = $maintenance->sendPending();
            [$explained, $explainFailed] = $postmortems->sendPending();
            $sent += $announced + $explained;
            $failed += $announceFailed + $explainFailed;
            $pruned = $notifier->prunePending();
            [$texted, $notTexted] = $texts->sendPending();

            $this->info("Sent {$sent}, failed {$failed}, forgot {$pruned} unconfirmed."
                .($confirmed + $unconfirmed > 0 ? " Webhook test calls: {$confirmed} confirmed, {$unconfirmed} not." : '')
                .($texted + $notTexted > 0 ? " Texts: {$texted} sent, {$notTexted} not." : ''));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
