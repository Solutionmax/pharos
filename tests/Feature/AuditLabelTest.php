<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use Tests\TestCase;

/** The audit log read "Api token created", "Auth 2fa_failed" and "2fa recovery_used". */
class AuditLabelTest extends TestCase
{
    public function test_an_action_reads_as_words(): void
    {
        $label = fn (string $action) => (new AuditEntry(['action' => $action]))->actionLabel();

        $this->assertSame('API token created', $label('api_token.created'));
        $this->assertSame('Auth two factor failed', $label('auth.2fa_failed'));
        $this->assertSame('Two factor recovery used', $label('2fa.recovery_used'));
        $this->assertSame('User page access changed', $label('user.page_access_changed'));
    }
}
