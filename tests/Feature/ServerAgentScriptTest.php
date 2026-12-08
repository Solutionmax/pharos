<?php

namespace Tests\Feature;

use App\Services\AgentScript;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** The agent people pipe into sh: served as it is in the repository, and plain POSIX sh. */
class ServerAgentScriptTest extends TestCase
{
    use RefreshDatabase;

    private function file(): string
    {
        return (string) file_get_contents(base_path(AgentScript::PATH));
    }

    public function test_the_served_agent_is_the_file_in_the_repository_with_only_the_address_filled_in(): void
    {
        config(['app.url' => 'https://status.example.net']);

        $response = $this->get('/agent')->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertEmpty($response->headers->getCookies());
        $served = explode("\n", (string) $response->getContent());
        $file = explode("\n", $this->file());
        $this->assertCount(count($file), $served);
        $differs = array_keys(array_diff_assoc($served, $file));
        $this->assertCount(1, $differs, 'Only the address line may differ.');
        $this->assertSame("PHAROS_URL='https://status.example.net'", $served[$differs[0]]);
        $this->assertSame("PHAROS_URL=''", $file[$differs[0]]);
    }

    public function test_an_address_with_a_quote_is_never_written_into_the_script(): void
    {
        config(['app.url' => "https://status.example.net/a'b"]);

        $this->get('/agent')->assertStatus(503);
    }

    public function test_the_agent_is_valid_posix_sh(): void
    {
        $syntax = new Process(['sh', '-n', base_path(AgentScript::PATH)]);
        $syntax->run();
        $this->assertTrue($syntax->isSuccessful(), $syntax->getErrorOutput());

        $shellcheck = trim((string) shell_exec('command -v shellcheck'));
        if ($shellcheck === '') {
            $this->markTestSkipped('shellcheck is not installed here.');
        }
        $lint = new Process([$shellcheck, '-s', 'sh', base_path(AgentScript::PATH)]);
        $lint->run();
        $this->assertTrue($lint->isSuccessful(), $lint->getOutput());
    }

    public function test_the_agent_only_reads_from_docker(): void
    {
        $script = $this->file();

        $this->assertDoesNotMatchRegularExpression('/docker\s+(?:container\s+)?(?:start|stop|restart|rm|kill|exec|run|pull|update|pause|unpause|create|rename|system|volume|network|image|compose)\b/', $script);
        $this->assertDoesNotMatchRegularExpression('/\b(?:nc|ncat|socat)\s+-l/', $script, 'The agent opens no port.');
        $this->assertStringContainsString('uninstall', $script);
        $this->assertStringContainsString('once', $script);
    }
}
