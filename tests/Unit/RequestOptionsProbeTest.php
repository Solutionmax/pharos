<?php

namespace Tests\Unit;

use App\Enums\CheckType;
use App\Models\Check;
use App\Models\Component;
use App\Services\CheckMessages;
use App\Services\Probe;
use App\Services\ProbeResult;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What an HTTP check sends with its request options, and which answers count as up. */
class RequestOptionsProbeTest extends TestCase
{
    use RefreshDatabase;

    private function safe(): SafeHttp
    {
        return new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ['203.0.113.10'];
            }
        };
    }

    /** @param array<string, mixed> $attributes */
    private function answer(string $target, array $attributes = []): ProbeResult
    {
        $check = (new Check)->forceFill(['type' => CheckType::Http, 'target' => $target, 'timeout_seconds' => 5, 'interval_seconds' => 60] + $attributes);

        return (new Probe($this->safe()))->run($check);
    }

    /** @return list<array{string, string}> */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => [$pair[0]->method(), $pair[0]->url()])->values()->all();
    }

    private function request(int $index): Request
    {
        return Http::recorded()->values()[$index][0];
    }

    public function test_a_check_without_options_sends_what_it_always_sent(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->assertTrue($this->answer('https://api.example.test/health')->ok);

        $request = $this->request(0);
        $this->assertSame('GET', $request->method());
        $this->assertSame('', $request->body());
        $this->assertSame(['Pharos/1.0 (status monitor)'], $request->header('User-Agent'));
        $this->assertSame(['identity'], $request->header('Accept-Encoding'));
        $this->assertSame([], $request->header('Content-Type'));
    }

    public function test_method_headers_and_body_go_out_as_filled_in(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->answer('https://api.example.test/health', [
            'request_method' => 'POST', 'request_content_type' => 'text/plain', 'request_body' => 'ping=1&x={"a": 1}',
            'request_headers' => [['name' => 'Authorization', 'value' => 'fixture-value', 'by' => 1], ['name' => 'user-agent', 'value' => 'Mine/1', 'by' => 1]],
        ]);

        $request = $this->request(0);
        $this->assertSame('POST', $request->method());
        $this->assertSame('ping=1&x={"a": 1}', $request->body());
        $this->assertSame(['text/plain'], $request->header('Content-Type'));
        $this->assertSame(['fixture-value'], $request->header('Authorization'));
        $this->assertSame(['Mine/1'], $request->toPsrRequest()->getHeader('User-Agent'), 'an own User-Agent replaces ours');
    }

    public function test_a_body_is_only_sent_with_post_and_put(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        foreach (['GET', 'HEAD', 'PUT'] as $method) {
            $this->answer('https://api.example.test/', ['request_method' => $method, 'request_body' => 'x', 'request_content_type' => 'text/plain']);
        }

        $this->assertSame(['GET', 'HEAD', 'PUT'], array_column($this->sent(), 0));
        $this->assertSame(['', '', 'x'], [$this->request(0)->body(), $this->request(1)->body(), $this->request(2)->body()]);
    }

    public function test_only_the_accepted_codes_are_up(): void
    {
        Http::fake(['*/401' => Http::response('', 401), '*/200' => Http::response('', 200), '*/204' => Http::response('', 204), '*/500' => Http::response('', 500), '*/503' => Http::response('', 503)]);
        $ok = fn (string $path, ?string $codes) => $this->answer('https://api.example.test/'.$path, ['accepted_codes' => $codes])->ok;

        $this->assertTrue($ok('200', null));
        $this->assertFalse($ok('401', null));
        $this->assertTrue($ok('401', '2xx,401'));
        $this->assertTrue($ok('204', '2xx,401'));
        $this->assertFalse($ok('204', '200'));
        $this->assertFalse($ok('200', '401'));
        $this->assertTrue($ok('503', '5xx'));
        $this->assertFalse($ok('500', '503'));

        $result = $this->answer('https://api.example.test/401', ['accepted_codes' => '401']);
        $this->assertSame('HTTP 401', $result->message);
        $this->assertSame(401, $result->httpStatus);
    }

    public function test_an_accepted_redirect_is_the_answer_and_is_not_followed(): void
    {
        Http::fake(['https://old.example.test/' => Http::response('', 301, ['Location' => 'https://new.example.test/']), 'https://new.example.test/' => Http::response('ok', 200)]);

        $result = $this->answer('https://old.example.test/', ['accepted_codes' => '301']);
        $this->assertTrue($result->ok);
        $this->assertSame('HTTP 301', $result->message);
        Http::assertSentCount(1);

        // 302 is not in the list: that redirect would be followed, and its end is not accepted.
        $this->assertFalse($this->answer('https://old.example.test/', ['accepted_codes' => '302'])->ok);
    }

    public function test_own_headers_stay_with_the_host_they_were_meant_for(): void
    {
        $headers = ['request_headers' => [['name' => 'Authorization', 'value' => 'fixture-value', 'by' => 1]]];
        Http::fake([
            'http://api.example.test/start' => Http::response('', 301, ['Location' => 'https://api.example.test/next']),
            'https://api.example.test/next' => Http::response('', 302, ['Location' => 'https://other.example.test/hop']),
            'https://other.example.test/hop' => Http::response('', 302, ['Location' => 'https://api.example.test/back']),
            'https://api.example.test/back' => Http::response('ok', 200),
        ]);

        $this->assertTrue($this->answer('http://api.example.test/start', $headers)->ok);

        $auth = Http::recorded()->map(fn (array $pair) => $pair[0]->hasHeader('Authorization'))->values()->all();
        $this->assertSame([true, true, false, false], $auth, 'https on the same host is the same host; once elsewhere they never come back');
    }

    public function test_another_port_or_a_step_back_to_http_is_another_host(): void
    {
        $headers = ['request_headers' => [['name' => 'X-Key', 'value' => 'fixture-value', 'by' => 1]]];
        foreach (['https://api.example.test:8443/x', 'http://api.example.test/x', 'https://api.example.test.evil.test/x', 'https://sub.api.example.test/x'] as $to) {
            $this->resetHttpFake();
            Http::fake(['https://api.example.test/' => Http::response('', 302, ['Location' => $to]), $to => Http::response('ok', 200)]);
            $this->answer('https://api.example.test/', $headers);
            $this->assertCount(2, $this->sent(), $to);
            $this->assertFalse($this->request(1)->hasHeader('X-Key'), $to);
        }
    }

    public function test_a_post_turns_into_a_get_after_301_302_and_303_and_stays_a_post_after_307(): void
    {
        $post = ['request_method' => 'POST', 'request_body' => 'x=1', 'request_content_type' => 'application/x-www-form-urlencoded'];
        foreach ([301 => 'GET', 302 => 'GET', 303 => 'GET', 307 => 'POST', 308 => 'POST'] as $code => $method) {
            $this->resetHttpFake();
            // The same address again: as a GET that is no loop.
            Http::fake(['https://api.example.test/in' => Http::response('', $code, ['Location' => '/out']), 'https://api.example.test/out' => Http::response('ok', 200)]);
            $this->assertTrue($this->answer('https://api.example.test/in', $post)->ok, (string) $code);
            $second = $this->request(1);
            $this->assertSame($method, $second->method(), (string) $code);
            $this->assertSame($method === 'POST' ? 'x=1' : '', $second->body(), (string) $code);
            $this->assertSame($method === 'POST', $second->hasHeader('Content-Type'), (string) $code);
        }

        $this->resetHttpFake();
        Http::fake(['*' => Http::sequence()->push('', 303, ['Location' => 'https://api.example.test/form'])->push('ok', 200)]);
        $this->assertTrue($this->answer('https://api.example.test/form', $post)->ok);
        $this->assertSame(['POST', 'GET'], array_column($this->sent(), 0));
    }

    public function test_a_put_keeps_its_method_after_301_and_a_head_stays_a_head(): void
    {
        Http::fake(['https://api.example.test/in' => Http::response('', 301, ['Location' => '/out']), 'https://api.example.test/out' => Http::response('', 200)]);
        $this->answer('https://api.example.test/in', ['request_method' => 'PUT', 'request_body' => 'x']);
        $this->answer('https://api.example.test/in', ['request_method' => 'HEAD']);
        $this->assertSame(['PUT', 'PUT', 'HEAD', 'HEAD'], array_column($this->sent(), 0));
    }

    public function test_a_body_is_never_passed_on_to_another_host(): void
    {
        foreach ([['POST', 307], ['POST', 308], ['PUT', 301], ['PUT', 302]] as [$method, $code]) {
            $this->resetHttpFake();
            Http::fake(['https://api.example.test/in' => Http::response('', $code, ['Location' => 'https://other.example.test/']), '*' => Http::response('ok', 200)]);
            $result = $this->answer('https://api.example.test/in', ['request_method' => $method, 'request_body' => 'password=fixture-value']);
            $this->assertFalse($result->ok);
            $this->assertSame('Redirect refused: the body does not go to another host', $result->message);
            Http::assertSentCount(1);
        }

        // As a GET without the body the check may go there.
        $this->resetHttpFake();
        Http::fake(['https://api.example.test/in' => Http::response('', 302, ['Location' => 'https://other.example.test/']), '*' => Http::response('ok', 200)]);
        $this->assertTrue($this->answer('https://api.example.test/in', ['request_method' => 'POST', 'request_body' => 'password=fixture-value'])->ok);
        $this->assertSame('', $this->request(1)->body());
    }

    public function test_the_address_check_of_a_redirect_still_holds_with_options(): void
    {
        Http::fake(['https://api.example.test/' => Http::response('', 307, ['Location' => 'http://169.254.169.254/latest/meta-data/'])]);
        $result = $this->answer('https://api.example.test/', ['request_headers' => [['name' => 'Metadata', 'value' => 'true', 'by' => 1]]]);
        $this->assertSame('Redirect refused: target is never allowed', $result->message);
        Http::assertSentCount(1);
    }

    public function test_values_that_cannot_be_read_any_more_stop_the_check_without_calling_it_down(): void
    {
        Http::fake();
        $check = (new Check)->forceFill(['type' => CheckType::Http, 'target' => 'https://api.example.test/', 'timeout_seconds' => 5]);
        $check->setRawAttributes($check->getAttributes() + ['request_headers' => 'made with another APP_KEY']);

        $result = (new Probe($this->safe()))->run($check);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->inconclusive);
        Http::assertNothingSent();
    }

    public function test_an_unwanted_2xx_is_not_called_an_error_on_the_status_page(): void
    {
        $check = new Check(['type' => 'http', 'target' => 'https://example.net']);
        $check->setRelation('component', new Component(['name' => 'Admin']));
        $result = new ProbeResult(false, 12, 'HTTP 200');

        $this->assertSame('Admin answered, but without the content we expect. We are looking into it.', CheckMessages::opened($check, $result));
        $this->assertSame('Admin shows unexpected content', CheckMessages::title($check, $result));
    }

    private function resetHttpFake(): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
    }
}
