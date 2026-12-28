<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Check;
use App\Models\Component;
use App\Models\ServerAgent;
use App\Models\Setting;
use App\Models\StatusPage;
use App\Models\User;
use App\Services\InstallSettings;
use App\Services\Probe;
use App\Services\SafeHttp;
use App\Services\ServerAgents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Request options on the component form: what may be saved, and that a header value never comes back out. */
class RequestOptionsFormTest extends TestCase
{
    use RefreshDatabase;

    private const HIDDEN = 'fixture-hidden-value';

    private User $admin;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $page = StatusPage::default();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->editor = User::factory()->create(['role' => UserRole::User]);
        $this->editor->statusPages()->attach($page->id, ['role' => 'editor']);
        $this->app->instance(SafeHttp::class, new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [$host === 'nas.lan.test' ? '192.168.1.20' : '203.0.113.40'];
            }
        });
    }

    /** @param array<string, mixed> $with */
    private function form(array $with = []): array
    {
        return $with + ['name' => 'API', 'status' => 1, 'source' => 'check', 'check_type' => 'http', 'check_target' => 'https://api.example.test/health', 'check_interval' => 60, 'enabled' => 1];
    }

    /** @param array<string, mixed> $with */
    private function add(array $with = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->post('/admin/components', $this->form($with));
    }

    /** @param array<string, mixed> $with */
    private function edit(Component $component, array $with = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->put('/admin/components/'.$component->id, $this->form($with));
    }

    private function withSavedValue(string $target = 'https://api.example.test/health'): Component
    {
        $this->add(['check_target' => $target, 'header_names' => ['Authorization'], 'header_values' => [self::HIDDEN]])->assertSessionHasNoErrors();

        return Component::firstOrFail();
    }

    /** @return array<string, string> */
    private function saved(Component $component): array
    {
        return array_column((array) $component->check()->firstOrFail()->request_headers, 'value', 'name');
    }

    public function test_a_check_saved_with_nothing_changed_stays_the_check_it_was(): void
    {
        $this->add(['request_method' => 'GET', 'request_content_type' => 'application/json', 'request_body' => '', 'header_names' => [''], 'header_values' => [''], 'accepted_codes' => '2xx'])->assertSessionHasNoErrors();
        $row = (array) DB::table('checks')->first();

        foreach (['request_method', 'request_headers', 'request_body', 'request_content_type', 'accepted_codes'] as $column) {
            $this->assertNull($row[$column], $column);
        }

        AuditEntry::query()->delete();
        $this->edit(Component::firstOrFail(), ['request_method' => 'GET', 'accepted_codes' => ''])->assertSessionHasNoErrors();
        $this->assertSame(0, AuditEntry::where('action', 'check.updated')->count(), 'saving the form untouched is no change');
    }

    public function test_the_options_are_saved_and_shown_again_without_the_value(): void
    {
        $this->add([
            'request_method' => 'POST', 'request_content_type' => 'text/plain', 'request_body' => 'login=probe',
            'header_names' => ['Authorization', 'X-Check'], 'header_values' => [self::HIDDEN, 'pharos-value'], 'accepted_codes' => '2xx, 401,401 ',
        ])->assertSessionHasNoErrors();
        $component = Component::firstOrFail();
        $check = $component->check;

        $this->assertSame('POST', $check->request_method);
        $this->assertSame('text/plain', $check->request_content_type);
        $this->assertSame('login=probe', $check->request_body);
        $this->assertSame('2xx,401', $check->accepted_codes);
        $this->assertSame(['Authorization' => self::HIDDEN, 'X-Check' => 'pharos-value'], $this->saved($component));

        $this->get('/admin/components/'.$component->id.'/edit')->assertOk()
            ->assertSee('Request options')->assertSee('value="Authorization"', false)->assertSee('login=probe')
            ->assertDontSee(self::HIDDEN)->assertDontSee('pharos-value');
    }

    public function test_values_are_encrypted_at_rest_and_leave_no_trace_in_audit_api_or_model_output(): void
    {
        $component = $this->withSavedValue();
        $this->edit($component, ['request_method' => 'POST', 'request_body' => 'field=fixture-hidden-body', 'header_names' => ['Authorization'], 'header_values' => ['fixture-hidden-second']])->assertSessionHasNoErrors();

        $raw = (string) json_encode(DB::table('checks')->get());
        $this->assertStringNotContainsString('fixture-hidden', $raw);
        $this->assertStringNotContainsString('Authorization', $raw);
        $this->assertStringNotContainsString('fixture-hidden', (string) json_encode(DB::table('audit_log')->get()));
        $this->assertSame('••••', AuditEntry::where('action', 'check.updated')->firstOrFail()->getAttribute('changes')['request_headers']['to']);

        $model = Component::with('check')->firstOrFail();
        $this->assertNotEmpty($model->check->request_headers);
        $this->assertStringNotContainsString('fixture-hidden', $model->toJson());
        $this->getJson('/api/v1/components')->assertOk()->assertDontSee('fixture-hidden')->assertDontSee('request_headers');
        $this->get('/admin/audit')->assertOk()->assertDontSee('fixture-hidden');
    }

    public function test_a_value_left_empty_keeps_the_saved_one_and_a_removed_row_removes_it(): void
    {
        $component = $this->withSavedValue();

        $this->edit($component, ['header_names' => ['authorization', 'X-Check'], 'header_values' => ['', 'pharos']])->assertSessionHasNoErrors();
        $this->assertSame(['authorization' => self::HIDDEN, 'X-Check' => 'pharos'], $this->saved($component));

        $this->edit($component, ['header_names' => ['X-Check'], 'header_values' => ['']])->assertSessionHasNoErrors();
        $this->assertSame(['X-Check' => 'pharos'], $this->saved($component));

        $this->edit($component)->assertSessionHasNoErrors();
        $this->assertNull($component->check()->firstOrFail()->request_headers);
    }

    /** Otherwise whoever may edit the target reads the value by pointing the check at a server of their own. */
    public function test_a_saved_value_does_not_follow_the_check_to_another_host(): void
    {
        $component = $this->withSavedValue();

        foreach (['https://evil.example.test/health', 'https://api.example.test:8443/health', 'http://api.example.test/health', 'https://api.example.test.evil.test/'] as $target) {
            $this->edit($component, ['check_target' => $target, 'header_names' => ['Authorization'], 'header_values' => ['']], $this->editor)
                ->assertSessionHasErrors('header_values.0');
        }
        $this->assertSame('https://api.example.test/health', $component->check()->firstOrFail()->target);

        // Another path on the same host is still the same target for a value, for whoever may use it: not an editor who never saw it.
        $elsewhere = ['check_target' => 'https://API.example.test/status', 'header_names' => ['Authorization'], 'header_values' => ['']];
        $this->edit($component, $elsewhere, $this->editor)->assertSessionHasErrors('header_names');
        $this->edit($component, $elsewhere)->assertSessionHasNoErrors();
        $this->assertSame(['Authorization' => self::HIDDEN], $this->saved($component));
    }

    public function test_a_typed_value_is_never_kept_in_the_session(): void
    {
        $this->add(['name' => '', 'header_names' => ['Authorization'], 'header_values' => [self::HIDDEN]])->assertSessionHasErrors('name');

        $this->assertSame(['Authorization'], session()->getOldInput('header_names'));
        $this->assertStringNotContainsString(self::HIDDEN, (string) json_encode(session()->all()));
        $this->get('/admin/components/create')->assertOk()->assertSee('value="Authorization"', false)->assertDontSee(self::HIDDEN);
    }

    public function test_headers_that_break_the_request_or_its_protection_are_refused(): void
    {
        $refused = [
            'Host', 'host', 'Content-Length', 'Transfer-Encoding', 'Connection', 'Keep-Alive', 'Proxy-Connection', 'Proxy-Authorization', 'TE', 'Trailer', 'Upgrade', 'Expect', 'Accept-Encoding', 'Content-Type',
            'X Check', 'X-Check:', "X-Check\r\nHost", ':authority', 'X-Chéck', str_repeat('a', 101),
        ];
        foreach ($refused as $name) {
            $this->add(['header_names' => [$name], 'header_values' => ['x']])->assertSessionHasErrors('header_names.0');
        }
        foreach (["a\r\nX-Evil: 1", "a\nb", "a\0b", "a\x7fb", str_repeat('v', 4097)] as $value) {
            $this->add(['header_names' => ['X-Check'], 'header_values' => [$value]])->assertSessionHasErrors('header_values.0');
        }
        $this->add(['header_names' => ['X-Check', 'x-check'], 'header_values' => ['a', 'b']])->assertSessionHasErrors('header_names.1');
        $this->add(['header_names' => ['X-Check'], 'header_values' => ['']])->assertSessionHasErrors('header_values.0');
        $this->add(['header_names' => [''], 'header_values' => ['lonely']])->assertSessionHasErrors('header_names.0');
        $names = array_map(fn (int $i) => 'X-'.$i, range(1, 11));
        $this->add(['header_names' => $names, 'header_values' => $names])->assertSessionHasErrors('header_names');
        $this->add(['header_names' => 'Host', 'header_values' => 'x'])->assertSessionHasErrors('header_names');
        $this->add(['header_names' => [['Host']], 'header_values' => [['x']]])->assertSessionHasErrors('header_names.0');

        $this->assertSame(0, Component::count());
    }

    public function test_the_error_never_repeats_the_value(): void
    {
        $this->add(['header_names' => ['X-Check'], 'header_values' => [self::HIDDEN."\nvalue"]])->assertSessionHasErrors('header_values.0');
        $this->assertStringNotContainsString(self::HIDDEN, (string) json_encode(session('errors')->all()));
    }

    public function test_method_body_and_content_type_are_bounded(): void
    {
        foreach (['DELETE', 'PATCH', 'get'] as $method) {
            $this->add(['request_method' => $method])->assertSessionHasErrors('request_method');
        }
        $this->add(['request_method' => 'POST', 'request_body' => str_repeat('é', 8193)])->assertSessionHasErrors('request_body');
        $this->add(['request_method' => 'POST', 'request_content_type' => "text/plain\r\nX: 1"])->assertSessionHasErrors('request_content_type');
        $this->assertSame(0, Component::count());

        // The body goes with POST and PUT only: with another method nothing of it is kept.
        $this->add(['request_method' => 'HEAD', 'request_body' => 'left over', 'request_content_type' => 'text/plain'])->assertSessionHasNoErrors();
        $this->assertNull(Check::firstOrFail()->request_body);
        $this->assertNull(Check::firstOrFail()->request_content_type);
    }

    public function test_accepted_codes_are_single_codes_and_ranges(): void
    {
        foreach (['600', '99', '20', '2x', 'xx2', '200-299', '200;401', 'abc', '2xx,,401x'] as $codes) {
            $this->add(['accepted_codes' => $codes])->assertSessionHasErrors('accepted_codes');
        }
        $this->add(['accepted_codes' => '2XX 301, 5xx'])->assertSessionHasNoErrors();
        $this->assertSame('2xx,301,5xx', Check::firstOrFail()->accepted_codes);
    }

    public function test_expected_text_cannot_be_combined_with_head(): void
    {
        $this->add(['request_method' => 'HEAD', 'expected_keyword' => 'ready'])->assertSessionHasErrors('expected_keyword');
        $this->add(['request_method' => 'HEAD', 'expected_keyword' => ''])->assertSessionHasNoErrors();
    }

    public function test_the_options_leave_with_the_http_check(): void
    {
        $component = $this->withSavedValue();
        $this->edit($component, ['check_type' => 'tcp', 'check_target' => 'api.example.test:443', 'header_names' => ['Authorization'], 'header_values' => [''], 'request_method' => 'POST', 'accepted_codes' => '401'])->assertSessionHasNoErrors();

        $check = $component->check()->firstOrFail();
        $this->assertNull($check->request_headers);
        $this->assertNull($check->request_method);
        $this->assertNull($check->accepted_codes);

        // Its row stays when the component becomes a server with the agent.
        $this->edit($component, ['header_names' => ['Authorization'], 'header_values' => [self::HIDDEN]])->assertSessionHasNoErrors();
        $this->assertTrue($component->check()->firstOrFail()->hasRequestOptions());
        app(ServerAgents::class)->syncCheck($component, new ServerAgent(['silent_minutes' => 5]));
        $this->assertFalse($component->check()->firstOrFail()->hasRequestOptions());
    }

    /** What an installation administrator approved on a private address is that request, not any request there. */
    public function test_an_editor_cannot_send_something_else_to_a_private_address_an_administrator_approved(): void
    {
        $this->add(['check_target' => 'http://nas.lan.test/api'])->assertSessionHasNoErrors();
        $component = Component::firstOrFail();
        $same = ['check_target' => 'http://nas.lan.test/api'];

        $this->edit($component, $same + ['name' => 'Renamed', 'accepted_codes' => '2xx,401'], $this->editor)->assertSessionHasNoErrors();
        $this->assertTrue($component->check()->firstOrFail()->allow_private);

        // Another text to look for is a question about a page the editor cannot open.
        $this->edit($component, $same + ['expected_keyword' => 'x'], $this->editor)->assertSessionHasErrors('expected_keyword');
        $this->edit($component, $same + ['expected_keyword' => 'x'])->assertSessionHasNoErrors();
        $this->edit($component, $same + ['name' => 'Again', 'expected_keyword' => 'x'], $this->editor)->assertSessionHasNoErrors();

        foreach ([['request_method' => 'POST', 'request_body' => 'reboot=1'], ['request_method' => 'HEAD'], ['header_names' => ['X-Role'], 'header_values' => ['admin']]] as $change) {
            $this->edit($component, $same + $change, $this->editor)->assertSessionHasErrors('check_target');
        }

        Setting::put(InstallSettings::EDITOR_PRIVATE_TARGETS, '1');
        $this->edit($component, $same + ['expected_keyword' => 'y'], $this->editor)->assertSessionHasNoErrors();
        $this->edit($component, $same + ['request_method' => 'HEAD'], $this->editor)->assertSessionHasNoErrors();
        $this->assertFalse($component->check()->firstOrFail()->allow_private, 'the editor took the check over');
    }

    public function test_an_app_key_that_changed_asks_for_the_values_again_instead_of_breaking_the_screen(): void
    {
        $component = $this->withSavedValue();
        DB::table('checks')->update(['request_headers' => 'made with another APP_KEY']);

        $this->get('/admin/components/'.$component->id.'/edit')->assertOk()->assertSee('Remove the saved headers and body');
        // Renaming the component must not quietly turn the check into one without its header.
        $this->edit($component, ['name' => 'Renamed'])->assertSessionHasErrors('header_names');
        $this->assertSame('made with another APP_KEY', DB::table('checks')->value('request_headers'));
        $this->edit($component, ['header_names' => ['Authorization'], 'header_values' => ['fixture-new']])->assertSessionHasNoErrors();
        $this->assertSame(['Authorization' => 'fixture-new'], $this->saved($component));

        // One of the two typed again is not both.
        DB::table('checks')->update(['request_method' => 'POST', 'request_headers' => 'made with another APP_KEY', 'request_body' => 'made with another APP_KEY']);
        $this->edit($component, ['request_method' => 'POST', 'header_names' => ['X-Key'], 'header_values' => ['new']])->assertSessionHasErrors('header_names');

        $this->edit($component, ['forget_request' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(DB::table('checks')->value('request_headers'));
        $this->get('/admin/components/'.$component->id.'/edit')->assertOk()->assertDontSee('Remove the saved headers and body');
    }

    public function test_the_saved_options_are_what_the_check_sends(): void
    {
        $component = $this->withSavedValue();
        Http::fake(['*' => Http::response('', 200)]);

        $this->assertTrue(app(Probe::class)->run($component->check()->firstOrFail())->ok);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', self::HIDDEN));
    }

    public function test_the_migration_goes_back_and_leaves_the_checks_alone(): void
    {
        $component = $this->withSavedValue();
        $migration = require database_path('migrations/2026_12_22_120100_add_request_options_to_checks.php');
        $migration->down();
        $this->assertSame('https://api.example.test/health', DB::table('checks')->value('target'));
        $migration->up();
        $this->assertNull($component->check()->firstOrFail()->request_headers);
    }
}
