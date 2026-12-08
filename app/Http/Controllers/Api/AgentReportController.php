<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\ServerAgent;
use App\Models\StatusPage;
use App\Services\PageContext;
use App\Services\ServerReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where the server agent sends its report. The key in the bearer header names one server
 * component. Nothing that came in goes back out: an unknown key gets an empty 401, a
 * refused report one fixed sentence, a stored one no content at all.
 */
class AgentReportController extends Controller
{
    /** One report a minute from the timer, and a few more by hand with "once". */
    public const PER_KEY_PER_MINUTE = 6;

    public function __invoke(Request $request, ServerReport $reports): Response
    {
        $agent = $this->agent((string) $request->bearerToken());
        if ($agent === null) {
            return response('', 401);
        }

        $bucket = 'pharos-agent-key:'.$agent->id;
        if (RateLimiter::tooManyAttempts($bucket, self::PER_KEY_PER_MINUTE)) {
            return response('', 429, ['Retry-After' => (string) RateLimiter::availableIn($bucket)]);
        }
        RateLimiter::hit($bucket, 60);

        $server = Component::withoutGlobalScope('status_page')->find($agent->component_id);
        $page = $server ? StatusPage::find($server->getAttribute('status_page_id')) : null;
        if ($server === null || $page === null || $page->archived_at !== null) {
            return response('', 403);
        }

        $input = $request->json()->all();
        $validator = Validator::make($input, ServerReport::rules((int) ($input['cores'] ?? 1)));
        if (array_diff(array_keys($input), ServerReport::KEYS) !== [] || $validator->fails()) {
            return response()->json(['message' => 'The report was refused. Update the agent from this status page and try again.'], 422);
        }

        // One report per server at a time: two at once (the agent installed twice with one key)
        // would both add the same new container. The second one simply comes again.
        $stored = Cache::lock('pharos-agent-report:'.$agent->id, 30)->get(function () use ($page, $reports, $agent, $server, $validator) {
            app(PageContext::class)->run($page->id, fn () => $reports->store($agent, $server, $validator->validated()));

            return true;
        });
        if ($stored !== true) {
            return response('', 429, ['Retry-After' => '5']);
        }

        return response()->noContent();
    }

    /** Found by the hash of the key, so a wrong key costs the same as a right one. */
    private function agent(string $key): ?ServerAgent
    {
        if (preg_match('/^pa_[A-Za-z0-9]{32}$/D', $key) !== 1) {
            return null;
        }
        $hash = ServerAgent::hashKey($key);
        $agent = ServerAgent::where('key_hash', $hash)->first();

        return $agent !== null && hash_equals($agent->key_hash, $hash) ? $agent : null;
    }
}
