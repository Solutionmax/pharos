<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Check;
use App\Models\CheckResult;
use App\Models\Component;
use App\Models\Incident;
use App\Models\StatusPage;
use App\Models\UptimeDay;
use App\Models\User;
use App\Services\PageContext;
use App\Services\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Try it now: one run with what is in the form, that leaves nothing behind and tells nothing extra. */
class TryCheckTest extends TestCase
{
    use RefreshDatabase;

    private const HIDDEN = 'fixture-hidden-value';

    private User $admin;

    private User $editor;

    private StatusPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->page = StatusPage::default();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->editor = User::factory()->create(['role' => UserRole::User]);
        $this->editor->statusPages()->attach($this->page->id, ['role' => 'editor']);
        $this->app->instance(SafeHttp::class, new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [$host === 'nas.lan.test' ? '192.168.1.20' : '203.0.113.40'];
            }
        });
    }

    /** @param array<string, mixed> $with */
    private function attempt(array $with = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson('/admin/pages/'.$this->page->id.'/components/try', $with + ['source' => 'check', 'check_type' => 'http', 'check_target' => 'https://api.example.test/health']);
    }

    private function savedComponent(string $target = 'https://api.example.test/health', bool $header = true): Component
    {
        $component = Component::create(['name' => 'API', 'source' => 'check']);
        Check::create(['component_id' => $component->id, 'type' => 'http', 'target' => $target, 'allow_private' => true,
            'request_headers' => $header ? [['name' => 'Authorization', 'value' => self::HIDDEN, 'by' => $this->admin->id]] : null]);

        return $component->fresh();
    }

    public function test_it_says_up_with_the_code_and_the_time_and_never_the_body(): void
    {
        Http::fake(['*' => Http::response('INTERNAL-BODY', 200, ['X-Internal' => 'INTERNAL-HEADER'])]);

        $answer = $this->attempt()->assertOk()->assertJsonPath('state', 'up')->assertJsonPath('label', 'Up')->assertJsonPath('facts.0', 'HTTP 200')->assertDontSee('INTERNAL');
        $this->assertMatchesRegularExpression('/^\d+ ms$/', $answer->json('facts.1'));
        $this->assertSame(['facts', 'label', 'note', 'state'], collect($answer->json())->keys()->sort()->values()->all());
    }

    public function test_it_says_down_in_plain_words(): void
    {
        Http::fake([
            '*/500' => Http::response('INTERNAL-BODY', 500), '*/text' => Http::response('INTERNAL-BODY', 200),
            '*/gone' => Http::response('', 302, ['Location' => 'https://intern.example.test/other-path']), 'https://intern.example.test/*' => Http::response('', 404),
        ]);

        $this->attempt(['check_target' => 'https://api.example.test/500'])->assertOk()->assertJsonPath('state', 'down')->assertJsonPath('facts.0', 'HTTP 500')->assertDontSee('INTERNAL');
        $this->attempt(['check_target' => 'https://api.example.test/text', 'expected_keyword' => 'ready'])->assertJsonPath('state', 'down')->assertJsonPath('note', 'Expected text is missing')->assertDontSee('INTERNAL');
        $this->attempt(['check_target' => 'https://api.example.test/500', 'accepted_codes' => '500'])->assertJsonPath('state', 'up');
        $this->attempt(['check_target' => 'https://api.example.test/gone'])->assertJsonPath('state', 'down')->assertJsonPath('facts.0', 'HTTP 404')->assertDontSee('other-path');
    }

    public function test_nothing_is_saved_and_nothing_changes(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $component = $this->savedComponent();
        AuditEntry::query()->delete();
        $before = [Component::firstOrFail()->toArray(), Check::firstOrFail()->getAttributes()];

        $this->attempt(['component' => $component->id, 'check_target' => 'https://api.example.test/other', 'request_method' => 'POST', 'request_body' => 'x'])->assertOk()->assertJsonPath('state', 'down');
        $this->attempt()->assertOk();

        $this->assertSame($before, [Component::firstOrFail()->toArray(), Check::firstOrFail()->getAttributes()]);
        foreach ([CheckResult::class, Incident::class, UptimeDay::class, AuditEntry::class] as $model) {
            $this->assertSame(0, $model::count(), $model);
        }
        $this->assertSame(1, Check::count());
        // One run each: a failure is not asked again, and the name of the component is not needed.
        Http::assertSentCount(2);
    }

    public function test_a_saved_value_is_used_for_its_own_host_only(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $rows = ['component' => $this->savedComponent()->id, 'header_names' => ['Authorization'], 'header_values' => ['']];

        $this->attempt($rows)->assertOk()->assertJsonPath('state', 'up')->assertDontSee(self::HIDDEN);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', self::HIDDEN));

        $this->attempt(['check_target' => 'https://evil.example.test/'] + $rows)->assertUnprocessable()->assertJsonValidationErrors('header_values.0')->assertDontSee(self::HIDDEN);
        Http::assertSentCount(1);
    }

    public function test_the_same_people_may_try_as_may_save(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $viewer = User::factory()->create(['role' => UserRole::User]);
        $viewer->statusPages()->attach($this->page->id, ['role' => 'viewer']);
        $stranger = User::factory()->create(['role' => UserRole::User]);
        $other = StatusPage::create(['name' => 'Other', 'slug' => 'other']);
        $stranger->statusPages()->attach($other->id, ['role' => 'editor']);

        $this->postJson('/admin/pages/'.$this->page->id.'/components/try', [])->assertUnauthorized();
        $this->attempt([], $viewer)->assertForbidden();
        $this->assertContains($this->attempt([], $stranger)->status(), [403, 404]);
        Http::assertNothingSent();
        $this->attempt([], $this->editor)->assertOk();

        // A component of another page is not there, so its saved values cannot be borrowed.
        $outside = app(PageContext::class)->run($other->id, fn () => $this->savedComponent());
        $this->attempt(['component' => $outside->id], $this->editor)->assertNotFound();
    }

    public function test_private_addresses_follow_the_rules_of_saving_and_are_not_named(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        foreach (['http://nas.lan.test/', 'http://192.168.1.20/'] as $target) {
            $answer = $this->attempt(['check_target' => $target], $this->editor)->assertOk()->assertJsonPath('state', 'down')->assertJsonPath('facts', []);
            $this->assertStringNotContainsString('192.168', (string) $answer->getContent());
        }
        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest/'] as $target) {
            $this->attempt(['check_target' => $target])->assertOk()->assertJsonPath('state', 'down');
        }
        Http::assertNothingSent();

        // An installation administrator may, and so may an editor with exactly what one approved.
        $this->attempt(['check_target' => 'http://nas.lan.test/'])->assertJsonPath('state', 'up');
        $approved = ['component' => $this->savedComponent('http://nas.lan.test/status', header: false)->id];
        $this->attempt($approved + ['check_target' => 'http://nas.lan.test/status'], $this->editor)->assertJsonPath('state', 'up');
        $this->attempt($approved + ['check_target' => 'http://nas.lan.test/status', 'request_method' => 'POST'], $this->editor)->assertJsonPath('state', 'down');
        $this->attempt($approved + ['check_target' => 'http://nas.lan.test/other'], $this->editor)->assertJsonPath('state', 'down');
    }

    /** One yes or no per try, ten a minute, would read a page nobody may see letter by letter. */
    public function test_an_editor_cannot_search_what_only_an_administrator_opened_up(): void
    {
        Http::fake(['*' => Http::response('INTERNAL-BODY', 200)]);
        $private = $this->savedComponent('http://nas.lan.test/status', header: false);
        $private->check->update(['expected_keyword' => 'BODY']);
        $try = ['component' => $private->id, 'check_target' => 'http://nas.lan.test/status'];

        $this->attempt($try + ['expected_keyword' => 'INTERNAL-B'], $this->editor)->assertUnprocessable()->assertJsonValidationErrors('expected_keyword');
        Http::assertNothingSent();
        $this->attempt($try + ['expected_keyword' => 'BODY'], $this->editor)->assertOk()->assertJsonPath('state', 'up');
        $this->attempt($try, $this->editor)->assertOk()->assertJsonPath('state', 'up');
        $this->attempt($try + ['expected_keyword' => 'INTERNAL-B'])->assertOk()->assertJsonPath('state', 'up');

        // The same for a page that only opens with a header value the editor never saw.
        $behind = ['component' => $this->savedComponent()->id, 'header_names' => ['Authorization'], 'expected_keyword' => 'INTERNAL-B'];
        $this->attempt($behind + ['header_values' => ['']], $this->editor)->assertUnprocessable()->assertJsonValidationErrors('expected_keyword');
        $this->attempt($behind + ['header_values' => ['typed by the editor']], $this->editor)->assertOk()->assertJsonPath('state', 'up');

        // A public page anyone can open is no secret, whoever saved the check.
        $public = $this->savedComponent('https://api.example.test/open', header: false);
        $this->attempt(['component' => $public->id, 'check_target' => 'https://api.example.test/open', 'expected_keyword' => 'INTERNAL-B'], $this->editor)->assertOk()->assertJsonPath('state', 'up');
    }

    /** A header value someone else typed opens doors: whoever cannot read it may not aim it at something else either. */
    public function test_an_editor_cannot_send_another_request_with_a_value_someone_else_typed(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $component = $this->savedComponent();
        $kept = ['component' => $component->id, 'header_names' => ['Authorization'], 'header_values' => ['']];
        $others = [
            ['request_method' => 'POST'],
            ['request_method' => 'PUT', 'request_body' => '{"role":"admin"}', 'request_content_type' => 'application/json'],
            ['check_target' => 'https://api.example.test/users/7'],
            ['header_names' => ['Authorization', 'X-Act-As'], 'header_values' => ['', 'someone']],
        ];

        foreach ($others as $other) {
            $this->attempt($other + $kept, $this->editor)->assertUnprocessable()->assertJsonValidationErrors('header_names')->assertDontSee(self::HIDDEN);
            $this->actingAs($this->editor)->put('/admin/pages/'.$this->page->id.'/components/'.$component->id, $other + $kept + ['name' => 'API', 'status' => 1, 'source' => 'check', 'check_type' => 'http', 'check_target' => 'https://api.example.test/health'])
                ->assertSessionHasErrors('header_names');
        }
        Http::assertNothingSent();
        $this->assertSame('https://api.example.test/health', $component->check->fresh()->target);

        // The request as it was saved, and other codes that count as up, are fine. So is a value of your own.
        $this->attempt($kept + ['accepted_codes' => '2xx, 401'], $this->editor)->assertOk()->assertJsonPath('state', 'up');
        $this->attempt(['request_method' => 'POST', 'header_values' => ['typed by the editor']] + $kept, $this->editor)->assertOk();
        $this->attempt(['request_method' => 'POST'] + $kept)->assertOk();
    }

    public function test_it_only_runs_the_checks_of_this_form(): void
    {
        Http::fake();
        foreach ([['check_type' => 'heartbeat'], ['check_type' => 'agent'], ['check_target' => ''], ['check_target' => 'nonsense'], ['check_target' => 'file:///etc/passwd'], ['request_method' => 'DELETE'], ['source' => 'manual']] as $bad) {
            $this->attempt($bad)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_it_is_limited(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        for ($i = 0; $i < 10; $i++) {
            $this->attempt()->assertOk();
        }
        $this->attempt()->assertStatus(429);
        Http::assertSentCount(10);
    }

    public function test_the_form_offers_it(): void
    {
        $this->actingAs($this->admin)->get('/admin/components/create')->assertOk()
            ->assertSee('Try it now')->assertSee('Runs this check once with what is filled in. Nothing is saved.')
            ->assertSee('components/try');
    }
}
