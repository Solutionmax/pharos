<?php

use App\Http\Controllers\Api\AgentReportController;
use App\Http\Controllers\Api\ProbeController;
use App\Http\Controllers\Api\WebCronController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/probe')->middleware('throttle:120,1,pharos-probe:')->group(function () {
    Route::get('jobs', [ProbeController::class, 'jobs']);
    Route::post('results', [ProbeController::class, 'results']);
});

// The server agent reports here. Per address on the route; per key in the controller.
Route::post('v1/agent/report', AgentReportController::class)->middleware('throttle:300,1,pharos-agent-report:');

Route::post('cron', WebCronController::class)->middleware('throttle:2,1,pharos-web-cron:');
