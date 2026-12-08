<?php

namespace App\Console\Commands;

use App\Services\MaintenanceNotifier;
use App\Services\PostmortemNotifier;
use App\Services\SubscriberNotifier;
use App\Services\WebhookSubscribers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NotifySubscribers extends Command
{
    protected $signature = 'pharos:notify';

    protected $description = 'Send queued incident e-mails and webhook posts to subscribers, make webhook test calls and forget stale sign-ups';

    public function handle(SubscriberNotifier $notifier, MaintenanceNotifier $maintenance, PostmortemNotifier $postmortems, WebhookSubscribers $webhooks): int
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

            $this->info("Sent {$sent}, failed {$failed}, forgot {$pruned} unconfirmed."
                .($confirmed + $unconfirmed > 0 ? " Webhook test calls: {$confirmed} confirmed, {$unconfirmed} not." : ''));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
