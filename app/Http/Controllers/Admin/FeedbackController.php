<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\License;
use App\Services\PageContext;
use App\Support\LicencePlan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** The Feedback button: one message to Pharos support, sent only when an admin presses Send. */
class FeedbackController extends Controller
{
    public const KINDS = ['idea' => 'Idea or wish', 'bug' => 'Something does not work', 'question' => 'Question'];

    public function store(Request $request, License $license)
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(self::KINDS))],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'email' => ['required', 'email', 'max:190'],
            'with_context' => ['sometimes', 'boolean'],
        ]);

        $url = (string) config('pharos.feedback_url');
        abort_if($url === '', 404);

        $version = (string) config('pharos.version');
        $body = [
            'kind' => $data['kind'],
            'message' => $data['message'],
            'email' => $data['email'],
            'name' => mb_substr((string) $request->user()->name, 0, 100),
            // Only with the box ticked; the dialog shows exactly these three values.
            'context' => $request->boolean('with_context') ? self::context($license, $version) : null,
        ];

        try {
            $response = Http::timeout(10)->acceptJson()->withUserAgent('Pharos/'.$version)->post($url, $body);
            $ticket = $response->status() === 201 ? (int) $response->json('ticket') : 0;
        } catch (\Throwable $e) {
            Log::warning('Feedback could not be sent: '.$e->getMessage());
            $ticket = 0;
        }

        if ($ticket < 1) {
            // The text stays in the form: nothing typed is lost to a network hiccup.
            return back()->withInput()->withErrors(['feedback' => __('Could not reach Pharos support. Your text is kept: try again, or mail support@solutionmax.net.')]);
        }

        return back()->with('status', __('Thanks, your feedback is with the Pharos team (ticket #:ticket). We answer at :email.', ['ticket' => $ticket, 'email' => $data['email']]));
    }

    /** @return array{version: string, plan: string, address: string} */
    public static function context(License $license, string $version): array
    {
        $address = (string) parse_url(app(PageContext::class)->page()->publicUrl(), PHP_URL_HOST);

        return ['version' => $version, 'plan' => LicencePlan::read($license)->name(), 'address' => mb_substr($address, 0, 255)];
    }
}
