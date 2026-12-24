<?php

use App\Http\Controllers\Admin\MonitoringSystemController;
use App\Http\Controllers\Admin\OutsideWatchController;
use App\Http\Controllers\Admin\PasskeyController;
use App\Http\Controllers\Admin\ProbeLocationController;
use App\Http\Controllers\AgentScriptController;
use App\Http\Controllers\Api\WebCronController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\ResolveStatusPage;
use App\Http\Middleware\UsePersonalTimezone;
use App\Support\StatelessRoutes;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

foreach (['admin' => 'admin.', 'admin/pages/{statusPage}' => 'page.admin.'] as $prefix => $names) {
    Route::prefix($prefix)->name($names)->middleware(['auth', AuthenticateSession::class, UsePersonalTimezone::class, NoStore::class, ResolveStatusPage::class])->group(function () {
        Route::get('locations', [ProbeLocationController::class, 'index'])->name('locations');
        Route::post('locations', [ProbeLocationController::class, 'store'])->name('locations.store');
        Route::get('locations/credential', [ProbeLocationController::class, 'credential'])->name('locations.credential');
        Route::delete('locations/{location}', [ProbeLocationController::class, 'destroy'])->name('locations.destroy');
    });
}

Route::prefix('admin')->name('admin.')->middleware(['auth', AuthenticateSession::class, UsePersonalTimezone::class, NoStore::class, EnsureAdmin::class])->group(function () {
    Route::get('system-monitoring', [MonitoringSystemController::class, 'index'])->name('system-monitoring');
    Route::put('system-monitoring/cron', [MonitoringSystemController::class, 'cron'])->name('system-monitoring.cron');
    Route::get('outside-watch', [OutsideWatchController::class, 'index'])->name('outside-watch');
    Route::put('outside-watch', [OutsideWatchController::class, 'save'])->name('outside-watch.save');
    Route::post('outside-watch/check-in', [OutsideWatchController::class, 'checkIn'])->middleware('throttle:6,1,pharos-outside-watch:')->name('outside-watch.check-in');
    Route::post('backup-destinations', [MonitoringSystemController::class, 'store'])->name('backup-destinations.store');
    Route::post('backup-destinations/{destination}/run', [MonitoringSystemController::class, 'run'])->middleware('throttle:2,1,pharos-backup-run:')->name('backup-destinations.run');
    Route::get('backup-destinations/{destination}/progress', [MonitoringSystemController::class, 'progress'])->name('backup-destinations.progress');
    Route::post('backup-destinations/{destination}/test', [MonitoringSystemController::class, 'test'])->middleware('throttle:6,1,pharos-backup-test:')->name('backup-destinations.test');
    Route::put('backup-destinations/{destination}/keep', [MonitoringSystemController::class, 'keep'])->name('backup-destinations.keep');
    Route::delete('backup-destinations/{destination}', [MonitoringSystemController::class, 'destroy'])->name('backup-destinations.destroy');
    Route::put('backup-passphrase', [MonitoringSystemController::class, 'passphrase'])->name('backup-passphrase.update');
    Route::delete('backup-passphrase', [MonitoringSystemController::class, 'removePassphrase'])->name('backup-passphrase.destroy');
});
Route::prefix('admin/passkeys')->name('admin.passkeys.')->middleware(['guest', NoStore::class, 'throttle:10,1,pharos-passkey-login:'])->group(function () {
    Route::post('login/options', [PasskeyController::class, 'loginOptions'])->name('login.options');
    Route::post('login', [PasskeyController::class, 'login'])->name('login');
});
Route::prefix('admin/profile/passkeys')->name('admin.profile.passkeys.')->middleware(['auth', AuthenticateSession::class, UsePersonalTimezone::class, NoStore::class, 'throttle:10,1,pharos-passkey-profile:'])->group(function () {
    Route::post('options', [PasskeyController::class, 'createOptions'])->name('options');
    Route::post('/', [PasskeyController::class, 'register'])->name('store');
    Route::patch('{passkey}', [PasskeyController::class, 'rename'])->name('rename');
    Route::delete('{passkey}', [PasskeyController::class, 'destroy'])->name('destroy');
});
// The server agent, to pipe into sh. No session, no cookie: curl fetches it.
Route::get('agent', AgentScriptController::class)->middleware('throttle:60,1,pharos-agent-script:')->withoutMiddleware(StatelessRoutes::MIDDLEWARE)->name('agent.script');
Route::get('cron/run', WebCronController::class)->middleware([NoStore::class, 'throttle:2,1,pharos-web-cron:'])->withoutMiddleware(StatelessRoutes::MIDDLEWARE)->name('cron.run');
