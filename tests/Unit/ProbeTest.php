<?php

namespace Tests\Unit;

use App\Enums\CheckType;
use App\Models\Check;
use App\Services\Probe;
use App\Services\ProbeResult;
use App\Services\SafeHttp;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProbeTest extends TestCase
{
    protected function check(CheckType $type, string $target): Check
    {
        return (new Check)->forceFill(['type' => $type, 'target' => $target, 'timeout_seconds' => 5, 'interval_seconds' => 60]);
    }

    public function test_an_http_check_never_reaches_cloud_metadata_or_this_machine(): void
    {
        Http::fake();

        foreach (['http://169.254.169.254/latest/meta-data/', 'http://127.0.0.1:8080/', 'http://[::1]/'] as $target) {
            $result = (new Probe)->run($this->check(CheckType::Http, $target));

            $this->assertFalse($result->ok, $target);
            $this->assertStringContainsString('never allowed', $result->message);
        }

        Http::assertNothingSent();
    }

    public function test_an_http_check_reads_the_status_code_and_never_follows_a_redirect_to_metadata(): void
    {
        Http::fake([
            '203.0.113.10/up' => Http::response('ok', 200),
            '203.0.113.10/down' => Http::response('nope', 503),
            '203.0.113.10/moved' => Http::response('', 302, ['Location' => 'http://169.254.169.254/']),
        ]);

        $this->assertTrue((new Probe)->run($this->check(CheckType::Http, 'http://203.0.113.10/up'))->ok);
        $this->assertFalse((new Probe)->run($this->check(CheckType::Http, 'http://203.0.113.10/down'))->ok);

        $moved = (new Probe)->run($this->check(CheckType::Http, 'http://203.0.113.10/moved'));
        $this->assertFalse($moved->ok);
        $this->assertSame('Redirect refused: target is never allowed', $moved->message);

        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
    }

    /** Names resolve without DNS: internal.example.test is on the LAN, every other name is public. */
    protected function safe(): SafeHttp
    {
        return new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return match (true) {
                    (bool) filter_var($host, FILTER_VALIDATE_IP) => [$host],
                    $host === 'internal.example.test' => ['10.1.2.3'],
                    default => ['203.0.113.10'],
                };
            }
        };
    }

    /** @param array<string, mixed> $attributes */
    protected function http(string $target, array $attributes = []): ProbeResult
    {
        return (new Probe($this->safe()))->run($this->check(CheckType::Http, $target)->forceFill($attributes));
    }

    public function test_a_redirect_is_followed_and_the_result_says_where_it_ended(): void
    {
        Http::fake([
            'http://203.0.113.10/old' => Http::response('', 301, ['Location' => 'https://www.example.test/new?session=secret']),
            'https://www.example.test/new?session=secret' => Http::response('welcome', 200),
        ]);

        $result = $this->http('http://203.0.113.10/old', ['expected_keyword' => 'welcome']);

        $this->assertTrue($result->ok);
        $this->assertSame('Redirected to https://www.example.test/new (1 redirect)', $result->message);
        Http::assertSentCount(2);
    }

    public function test_three_redirects_with_relative_locations_are_followed_with_get(): void
    {
        Http::fake([
            'http://203.0.113.10/a/start' => Http::response('', 302, ['Location' => '/b/next']),
            'http://203.0.113.10/b/next' => Http::response('', 303, ['Location' => 'last']),
            'http://203.0.113.10/b/last' => Http::response('', 307, ['Location' => '//other.example.test/done#top']),
            'http://other.example.test/done' => Http::response('fine', 200),
        ]);

        $result = $this->http('http://203.0.113.10/a/start');

        $this->assertTrue($result->ok, (string) $result->message);
        $this->assertSame('Redirected to http://other.example.test/done (3 redirects)', $result->message);
        $this->assertSame(['GET', 'GET', 'GET', 'GET'], Http::recorded()->map(fn ($pair) => $pair[0]->method())->all());
    }

    public function test_only_a_2xx_at_the_end_of_the_chain_is_up(): void
    {
        Http::fake([
            'http://203.0.113.10/gone' => Http::response('', 301, ['Location' => 'https://new.example.test/missing']),
            'https://new.example.test/missing' => Http::response('ready', 404),
            'http://203.0.113.10/bare' => Http::response('', 302),
            'http://203.0.113.10/keyword' => Http::response('ready', 302, ['Location' => '/elsewhere']),
            'http://203.0.113.10/elsewhere' => Http::response('nothing here', 200),
        ]);

        $gone = $this->http('http://203.0.113.10/gone');
        $this->assertFalse($gone->ok);
        $this->assertSame('HTTP 404, redirected to https://new.example.test/missing (1 redirect)', $gone->message);

        // A redirect without a Location is an answer, and not a 2xx.
        $bare = $this->http('http://203.0.113.10/bare');
        $this->assertFalse($bare->ok);
        $this->assertSame('HTTP 302', $bare->message);

        // The expected text is looked for in the last body, not in the redirect.
        $keyword = $this->http('http://203.0.113.10/keyword', ['expected_keyword' => 'ready']);
        $this->assertFalse($keyword->ok);
        $this->assertSame('Expected text is missing, redirected to http://203.0.113.10/elsewhere (1 redirect)', $keyword->message);
    }

    public function test_a_redirect_to_this_machine_a_private_network_or_metadata_is_refused_before_any_request(): void
    {
        $refused = [
            'http://127.0.0.1:8080/' => 'never allowed',
            'http://[::1]/' => 'never allowed',
            'http://[::ffff:169.254.169.254]/' => 'never allowed',
            'http://169.254.169.254/latest/meta-data/' => 'never allowed',
            'http://localhost.example.test.@127.0.0.1/' => 'invalid',
            'http://10.0.0.5/' => 'private network',
            'http://internal.example.test/' => 'private network',
            'file:///etc/passwd' => 'invalid',
            'gopher://203.0.113.20:70/_stats' => 'invalid',
            'ftp://203.0.113.20/' => 'invalid',
            'http://2130706433/' => 'invalid',
            'http://0x7f000001/' => 'invalid',
            'http://127.1/' => 'invalid',
            'http://[fe80::1%25eth0]/' => 'invalid',
            'http://user:pass@203.0.113.20/' => 'invalid',
            'http://203.0.113.20:0/' => 'invalid',
            'http:no-host' => 'invalid',
        ];

        foreach ($refused as $location => $why) {
            Http::fake(['http://203.0.113.10/moved' => Http::response('', 302, ['Location' => $location])]);

            $result = $this->http('http://203.0.113.10/moved');

            $this->assertFalse($result->ok, $location);
            $this->assertStringStartsWith('Redirect refused: ', (string) $result->message, $location);
            $this->assertStringContainsString($why, (string) $result->message, $location);
            Http::assertSentCount(1);
            $this->resetHttpFake();
        }
    }

    public function test_a_public_site_may_not_redirect_an_administrators_check_into_the_lan(): void
    {
        Http::fake([
            'http://203.0.113.10/moved' => Http::response('', 302, ['Location' => 'http://10.0.0.5/admin']),
            'http://10.0.0.4/' => Http::response('', 301, ['Location' => 'http://internal.example.test/login']),
            'http://internal.example.test/login' => Http::response('nas', 200),
            'http://10.0.0.6/' => Http::response('', 301, ['Location' => 'http://127.0.0.1/']),
        ]);

        // Saved by an installation administrator: private targets are fine, a public one may not bounce there.
        $public = $this->http('http://203.0.113.10/moved', ['allow_private' => true]);
        $this->assertFalse($public->ok);
        $this->assertSame('Redirect refused: target is on a private network', $public->message);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '10.0.0.5'));

        // A check on the LAN may move around the LAN, as http://nas to https://nas does.
        $this->assertTrue($this->http('http://10.0.0.4/', ['allow_private' => true])->ok);

        // This machine stays out of reach for everyone.
        $this->assertSame('Redirect refused: target is never allowed', $this->http('http://10.0.0.6/', ['allow_private' => true])->message);
    }

    public function test_a_chain_that_left_the_lan_may_not_come_back_into_it(): void
    {
        Http::fake([
            'http://10.0.0.4/out' => Http::response('', 302, ['Location' => 'http://203.0.113.10/bounce']),
            'http://203.0.113.10/bounce' => Http::response('', 302, ['Location' => 'http://10.0.0.5/admin']),
        ]);

        $result = $this->http('http://10.0.0.4/out', ['allow_private' => true]);

        $this->assertSame('Redirect refused: target is on a private network', $result->message);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '10.0.0.5'));
    }

    public function test_cloud_metadata_outside_link_local_is_never_reached_even_from_the_lan(): void
    {
        foreach (['100.100.100.200', '192.0.0.192', '168.63.129.16', '[fd00:ec2::254]'] as $metadata) {
            $this->resetHttpFake();
            Http::fake(['http://10.0.0.4/' => Http::response('', 302, ['Location' => "http://{$metadata}/latest/meta-data/"])]);

            $result = $this->http('http://10.0.0.4/', ['allow_private' => true]);

            $this->assertSame('Redirect refused: target is never allowed', $result->message, $metadata);
            Http::assertSentCount(1);
        }
    }

    public function test_userinfo_is_never_sent_in_plain_text_after_https(): void
    {
        Http::fake(['https://u:p@203.0.113.10/a' => Http::response('', 302, ['Location' => 'http://u:p@203.0.113.10/b'])]);

        $this->assertSame('Redirect refused: target is invalid', $this->http('https://u:p@203.0.113.10/a')->message);
        Http::assertSentCount(1);
    }

    public function test_whether_the_target_is_on_the_lan_is_judged_on_the_address_it_was_sent_to(): void
    {
        // Public for the request, private for anyone who asks again: the redirect still may not go into the LAN.
        $safe = new class extends SafeHttp
        {
            public int $lookups = 0;

            public function addresses(string $host): array
            {
                return match (true) {
                    (bool) filter_var($host, FILTER_VALIDATE_IP) => [$host],
                    $host === 'flip.example.test' => ++$this->lookups === 1 ? ['203.0.113.10'] : ['10.9.9.9'],
                    default => ['203.0.113.10'],
                };
            }
        };
        Http::fake(['http://flip.example.test/' => Http::response('', 302, ['Location' => 'http://10.0.0.5/'])]);

        $result = (new Probe($safe))->run($this->check(CheckType::Http, 'http://flip.example.test/')->forceFill(['allow_private' => true]));

        $this->assertSame('Redirect refused: target is on a private network', $result->message);
        Http::assertSentCount(1);
    }

    public function test_a_password_in_the_target_stays_on_its_own_host_and_out_of_the_message(): void
    {
        Http::fake([
            'http://admin:s3cret@203.0.113.10/a' => Http::response('', 302, ['Location' => '/b']),
            'http://admin:s3cret@203.0.113.10/b' => Http::response('ok', 200),
            'http://admin:s3cret@203.0.113.10/away' => Http::response('', 302, ['Location' => 'http://admin:s3cret@other.example.test/']),
        ]);

        $same = $this->http('http://admin:s3cret@203.0.113.10/a');
        $this->assertTrue($same->ok);
        $this->assertSame('Redirected to http://203.0.113.10/b (1 redirect)', $same->message);

        $away = $this->http('http://admin:s3cret@203.0.113.10/away');
        $this->assertSame('Redirect refused: target is invalid', $away->message);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'other.example.test'));
    }

    public function test_five_redirects_are_followed_and_the_sixth_is_down(): void
    {
        Http::fake(function ($request) {
            $n = (int) substr((string) parse_url($request->url(), PHP_URL_PATH), 2);

            return $n < 9 ? Http::response('', 302, ['Location' => '/r'.($n + 1)]) : Http::response('end', 200);
        });

        $this->assertTrue($this->http('http://203.0.113.10/r4')->ok);
        Http::assertSentCount(6);

        $this->resetHttpFake();
        Http::fake(fn ($request) => Http::response('', 302, ['Location' => '/r'.((int) substr((string) parse_url($request->url(), PHP_URL_PATH), 2) + 1)]));

        $result = $this->http('http://203.0.113.10/r0');
        $this->assertFalse($result->ok);
        $this->assertSame('Too many redirects', $result->message);
        Http::assertSentCount(6);
    }

    public function test_a_redirect_loop_is_down_without_going_round(): void
    {
        Http::fake([
            'http://203.0.113.10/a' => Http::response('', 302, ['Location' => '/b']),
            'http://203.0.113.10/b' => Http::response('', 302, ['Location' => 'http://203.0.113.10/a#again']),
        ]);

        $result = $this->http('http://203.0.113.10/a');

        $this->assertFalse($result->ok);
        $this->assertSame('Redirect loop', $result->message);
        Http::assertSentCount(2);
    }

    public function test_the_redirects_share_the_timeout_of_the_check(): void
    {
        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];
            if (str_ends_with($request->url(), '/slow')) {
                usleep(300000);

                return Http::response('', 302, ['Location' => '/next']);
            }

            return Http::response('ok', 200);
        });

        $this->assertTrue($this->http('http://203.0.113.10/slow', ['timeout_seconds' => 2])->ok);
        $this->assertCount(2, $timeouts);
        $this->assertLessThanOrEqual(2, $timeouts[0]);
        $this->assertLessThan(1.75, $timeouts[1], 'The second request got the whole timeout again');
    }

    public function test_a_chain_that_used_up_the_timeout_sends_nothing_more(): void
    {
        Http::fake(function ($request) {
            usleep(1050000);

            return Http::response('', 302, ['Location' => '/next']);
        });

        $result = $this->http('http://203.0.113.10/slow', ['timeout_seconds' => 1]);

        $this->assertFalse($result->ok);
        $this->assertSame('Timed out', $result->message);
        Http::assertSentCount(1);
    }

    /** A new set of fakes and an empty record, so each case counts its own requests. */
    protected function resetHttpFake(): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
    }

    public function test_a_tcp_check_refuses_this_machine_and_link_local(): void
    {
        foreach (['127.0.0.1:22', '169.254.169.254:80', '[::1]:22'] as $target) {
            $result = (new Probe)->run($this->check(CheckType::Tcp, $target));

            $this->assertFalse($result->ok, $target);
            $this->assertStringContainsString('never allowed', $result->message);
        }
    }

    public function test_tcp_vets_the_same_dns_answer_it_would_connect_to(): void
    {
        $safe = new class extends SafeHttp
        {
            public int $calls = 0;

            public function addresses(string $host): array
            {
                return ++$this->calls === 1 ? ['127.0.0.1'] : ['203.0.113.10'];
            }
        };
        $result = (new Probe($safe))->run($this->check(CheckType::Tcp, 'changing.example.test:80'));
        $this->assertFalse($result->ok);
        $this->assertSame(1, $safe->calls);
    }

    public function test_unresolved_http_target_never_reaches_the_client(): void
    {
        Http::fake();
        $safe = new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return [];
            }
        };
        $result = (new Probe($safe))->run($this->check(CheckType::Http, 'https://missing.example.test/'));
        $this->assertFalse($result->ok);
        Http::assertNothingSent();
    }
}
