<?php

use App\Console\Commands\RunRemoteBackups;
use App\Models\CheckResult;
use App\Models\PasskeyChallenge;
use App\Models\ProbeJob;
use App\Models\ProbeSample;
use App\Models\ServerSample;
use App\Services\Audit;
use App\Services\FallbackCopy;
use App\Services\Heartbeat;
use App\Services\OutgoingWebhook;
use App\Services\ReportedUptime;
use Illuminate\Support\Facades\Schedule;

// One entry point for both deployment shapes: a real scheduler on a VPS, or a
// single cPanel cron line calling `php artisan schedule:run` every minute.
// withoutOverlapping(10): a run that is killed halfway (a restart, a full disk) leaves its
// lock behind. Laravel keeps that lock for 24 hours, so checks and mail stopped for a day;
// every task here is done within a minute, so ten is plenty and heals itself.
Schedule::command('pharos:check')->everyMinute()->withoutOverlapping(10);

// The audit trail is append-only, so age is the only thing that bounds it.
Schedule::call(fn () => Audit::prune())->dailyAt('03:20')->name('prune-audit-log');

// Raw check results are only read for the beat strip; the uptime bar uses the daily roll-up.
Schedule::call(fn () => CheckResult::prune())->dailyAt('03:25')->name('prune-check-results');
// What server agents reported, kept as long as the check results.
Schedule::call(fn () => ServerSample::prune())->dailyAt('03:30')->name('prune-server-samples');
Schedule::call(fn () => ServerSample::thin())->dailyAt('03:40')->name('thin-server-samples');

// Components that something else keeps up to date have no probe to count; this credits
// the time they spent in their reported status. Never overlaps itself, or one minute counts twice.
Schedule::call(fn () => app(ReportedUptime::class)->tick())->everyMinute()->name('credit-reported-uptime')->withoutOverlapping(10);

// Planned work: announce, start and complete maintenance windows. Runs before
// pharos:notify in the same minute, so an announcement is mailed straight away.
Schedule::command('pharos:maintenance')->everyMinute()->withoutOverlapping(10);

// The subscriber outbox. An incident update only queues rows; this is what sends them.
Schedule::command('pharos:notify')->everyMinute()->withoutOverlapping(10);

Schedule::call(fn () => app(OutgoingWebhook::class)->sendPending())->everyMinute()->name('deliver-webhooks')->withoutOverlapping(10);

Schedule::command('pharos:probe-remote')->everyMinute()->withoutOverlapping(10);
Schedule::call(function () {
    ProbeJob::where('expires_at', '<', now()->subDay())->delete();
    ProbeSample::where('checked_at', '<', now()->subDays(2))->delete();
})->daily()->name('prune-probe-results');
// Version only, once a day; see App\Services\Heartbeat. Returns nothing: Laravel reads false, "nothing
// to send this hour", as a failed task and logged an error every hour.
Schedule::call(function (): void {
    app(Heartbeat::class)->send();
})->hourly()->name('heartbeat');
Schedule::command('pharos:backup-remote')->dailyAt(RunRemoteBackups::DAILY_AT)->withoutOverlapping(20);

Schedule::call(fn () => PasskeyChallenge::where('expires_at', '<', now()->subDay())->delete())->daily()->name('prune-passkey-challenges');

// The static copy of the public pages, last in the minute so it carries what the
// checks and the outbox just changed. Only uploads what changed; never throws.
Schedule::command('pharos:fallback-copy')->everyMinute()->when(fn () => FallbackCopy::enabled())->withoutOverlapping(10);
