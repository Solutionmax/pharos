<?php

namespace App\Http\Middleware;

use App\Services\RequestBodyLimits;
use Closure;
use Illuminate\Http\Request;

class MonitoringRequestLimits
{
    public function handle(Request $request, Closure $next)
    {
        if (! in_array(RequestBodyLimits::limit($request), [16384, RequestBodyLimits::AGENT_REPORT], true)) {
            return $next($request);
        }
        abort_if(RequestBodyLimits::tooLarge($request), 413);

        return $next($request);
    }
}
