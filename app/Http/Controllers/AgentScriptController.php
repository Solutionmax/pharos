<?php

namespace App\Http\Controllers;

use App\Services\AgentScript;
use Symfony\Component\HttpFoundation\Response;

/** GET /agent: the server agent, as text, for curl to pipe into sh. */
class AgentScriptController extends Controller
{
    public function __invoke(): Response
    {
        $script = AgentScript::render();
        if ($script === null) {
            return response("echo 'pharos-agent: this Pharos has no usable APP_URL, so the agent cannot know where to report.' >&2; exit 1\n", 503, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response($script, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'inline; filename="pharos-agent"',
        ]);
    }
}
