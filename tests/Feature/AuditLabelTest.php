<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The audit log read "Api token created", "Auth 2fa_failed" and "2fa recovery_used". */
class AuditLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_action_reads_as_words(): void
    {
        $label = fn (string $action) => (new AuditEntry(['action' => $action]))->actionLabel();

        $this->assertSame('API token created', $label('api_token.created'));
        $this->assertSame('Auth two factor failed', $label('auth.2fa_failed'));
        $this->assertSame('Two factor recovery used', $label('2fa.recovery_used'));
        $this->assertSame('User page access changed', $label('user.page_access_changed'));
    }

    /** Settings read as their keys ("Update.keep backups 3"), and a first save as a bare "Setting created". */
    public function test_a_setting_reads_as_words_and_its_first_value_is_kept(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::put('update.keep_backups', '3');
        Setting::put('update.keep_backups', '5');
        Setting::put('mail.password', 'hunter2');

        $first = AuditEntry::where('action', 'setting.created')->where('subject_label', 'update.keep_backups')->firstOrFail();
        $this->assertSame('Update: keep backups', $first->subjectText());
        $this->assertSame([['field' => 'Value', 'from' => null, 'to' => '3', 'plain' => false]], $first->changeLines());
        $this->assertSame('5', AuditEntry::where('action', 'setting.updated')->firstOrFail()->changeLines()[0]['to']);
        $this->assertSame('****', AuditEntry::where('subject_label', 'mail.password')->firstOrFail()->changeLines()[0]['to']);
        $this->assertSame('Website', (new AuditEntry(['subject_type' => 'Component', 'subject_label' => 'Website']))->subjectText());
    }

    /** QA did not see a line for changing a destination's moments or for removing it. */
    public function test_a_destinations_moments_and_its_removal_are_in_the_log(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $endpoint = WebhookEndpoint::create(['label' => '#ops', 'url' => 'https://203.0.113.11/hook', 'format' => 'generic']);

        $this->put('/admin/integrations/notifications/'.$endpoint->id.'/events', ['events' => ['incident.resolved']])->assertSessionHasNoErrors();
        $this->delete('/admin/integrations/notifications/'.$endpoint->id)->assertSessionHasNoErrors();

        $changed = AuditEntry::where('action', 'notification.updated')->firstOrFail();
        $this->assertSame('Events', $changed->changeLines()[0]['field']);
        $this->assertStringContainsString('incident.resolved', (string) $changed->changeLines()[0]['to']);
        $this->assertSame('#ops', AuditEntry::where('action', 'notification.deleted')->firstOrFail()->subject_label);
    }
}
