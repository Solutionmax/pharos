<?php

use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\ComponentController;
use App\Http\Controllers\Api\HeartbeatController;
use App\Http\Controllers\Api\IncidentController;
use App\Http\Controllers\Api\KumaController;
use App\Http\Middleware\ApiTokenAuth;
use App\Http\Middleware\FeatureRequestLimits;
use App\Http\Middleware\ResolveStatusPage;
use Illuminate\Support\Facades\Route;

// Path and shape match Cachet 2.x on purpose: existing scripts keep working.
Route::prefix('v1')->group(function () {
    Route::get('components', [ComponentController::class, 'index']);
    Route::get('components/{component}', [ComponentController::class, 'show']);
    Route::get('incidents', [IncidentController::class, 'index']);
    // Per IP, with its own bucket: a job pings once a minute at most, but many
    // jobs behind one NAT add up, and they must not use up the write budget.
    // GET too: `curl -fsS URL` and wget from a cron job send GET (and HEAD comes with it).
    Route::match(['get', 'post'], 'heartbeat/{token}', [HeartbeatController::class, 'ping'])->middleware('throttle:120,1,heartbeat');

    Route::middleware([ApiTokenAuth::class, FeatureRequestLimits::class, 'throttle:60,1,api-write'])->group(function () {
        Route::post('integrations/kuma/{component}', KumaController::class);
        // The first address the guide gave out; Kuma notifications saved with it keep working.
        Route::post('kuma/components/{component}', KumaController::class);
        // Prometheus Alertmanager and Grafana alerting; the label pharos_component picks the component.
        Route::post('alertmanager', AlertController::class);
        Route::post('grafana', AlertController::class);
        Route::put('components/{component}', [ComponentController::class, 'update']);
        Route::post('components/{component}', [ComponentController::class, 'update']); // Cachet 2.x used POST
        Route::post('incidents', [IncidentController::class, 'store']);
        Route::post('incidents/{incident}/updates', [IncidentController::class, 'addUpdate']);
    });
});

require __DIR__.'/public-features-api.php';

foreach (Route::getRoutes()->getRoutes() as $original) {
    if (! str_starts_with($original->uri(), 'api/v1/')) {
        continue;
    }
    $original->middleware(ResolveStatusPage::class);
    $action = $original->getAction();
    $copy = clone $original;
    $copy->setUri('api/v1/pages/{slug}/'.substr($original->uri(), strlen('api/v1/')));
    if (isset($action['as'])) {
        $action['as'] = 'page.'.$action['as'];
    }
    // Treat the rewritten tenant URI as authoritative when cache reconstructs it.
    $action['prefix'] = '';
    $copy->setAction($action);
    Route::getRoutes()->add($copy);
}

require __DIR__.'/monitoring-api.php';
