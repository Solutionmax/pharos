<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Passkey;
use App\Models\User;
use App\Services\Totp;
use App\Services\TotpQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Two factor asked people to type a 32 character key into their phone, the recovery
 * codes could only be copied one by one, and a passkey kept the name it was given.
 */
class ProfileTwoStepsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['name' => 'Anita de Vries', 'email' => 'anita@example.net', 'password' => Hash::make('correct-horse-battery'), 'role' => 'admin']);
        $this->actingAs($this->user);
    }

    public function test_the_qr_code_is_drawn_here_from_the_otpauth_link(): void
    {
        $svg = TotpQr::svg('otpauth://totp/Northwind:anita%40example.net?secret=JBSWY3DPEHPK3PXP&issuer=Northwind');

        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $svg, 'the secret is in the pattern, not in the markup');
        $this->assertStringNotContainsString('http', str_replace('http://www.w3.org/2000/svg', '', $svg), 'nothing is fetched from elsewhere');
    }

    public function test_setting_up_shows_the_qr_code_with_the_key_by_hand_folded_away(): void
    {
        $this->post('/admin/profile/two-factor');
        $secret = $this->user->fresh()->totp_secret;

        $html = (string) $this->get('/admin/profile')->assertOk()->getContent();
        $this->assertStringContainsString('class="pf-qr"', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('Scan this code with your authenticator app.', $html);
        $this->assertMatchesRegularExpression('~<details[^>]*>\s*<summary>Enter the key by hand<span class="beta-chevron".*?'.preg_quote(substr($secret, 0, 4), '~').'~s', $html);
    }

    public function test_the_recovery_codes_can_be_copied_downloaded_and_printed(): void
    {
        $this->post('/admin/profile/two-factor');
        $secret = $this->user->fresh()->totp_secret;
        $response = $this->followingRedirects()->post('/admin/profile/two-factor/confirm', ['code' => app(Totp::class)->at($secret, intdiv(time(), Totp::PERIOD))]);

        $response->assertOk()
            ->assertSee('Copy all codes')
            ->assertSee('download="', false)
            ->assertSee('-recovery-codes.txt"', false)
            ->assertSee('href="data:text/plain;charset=utf-8,', false)
            ->assertSee('data-print', false);
        $html = (string) $response->getContent();
        preg_match('~id="recovery-codes-text"[^>]*>(.*?)</pre>~s', $html, $m);
        $this->assertNotEmpty($m, 'the text to copy');
        $text = html_entity_decode($m[1]);
        $this->assertStringContainsString('anita@example.net', $text);
        $this->assertSame(10, preg_match_all('~^[a-z0-9]{5}-[a-z0-9]{5}$~m', $text), 'one code per line');
    }

    public function test_a_passkey_is_renamed_without_the_password(): void
    {
        $key = Passkey::create(['user_id' => $this->user->id, 'credential_id' => 'cred-1', 'public_key' => 'pk', 'name' => 'Northwind', 'counter' => 0]);

        $this->patch('/admin/profile/passkeys/'.$key->id, ['name' => 'MacBook Air (Touch ID)'])
            ->assertRedirect()->assertSessionHas('status', 'Passkey renamed.');

        $this->assertSame('MacBook Air (Touch ID)', $key->fresh()->name);
        $this->assertTrue(AuditEntry::where('action', 'passkey.renamed')->exists());
        $this->get('/admin/profile')->assertSee('value="MacBook Air (Touch ID)"', false)->assertSee('Save name');
    }

    public function test_a_passkey_name_is_required_and_bounded(): void
    {
        $key = Passkey::create(['user_id' => $this->user->id, 'credential_id' => 'cred-1', 'public_key' => 'pk', 'name' => 'Laptop', 'counter' => 0]);

        $this->patch('/admin/profile/passkeys/'.$key->id, ['name' => ''])->assertSessionHasErrors('name');
        $this->patch('/admin/profile/passkeys/'.$key->id, ['name' => str_repeat('a', 101)])->assertSessionHasErrors('name');
        $this->assertSame('Laptop', $key->fresh()->name);
    }

    public function test_someone_else_cannot_rename_your_passkey(): void
    {
        $other = User::create(['name' => 'Bo', 'email' => 'bo@example.net', 'password' => Hash::make('correct-horse-battery'), 'role' => 'admin']);
        $key = Passkey::create(['user_id' => $other->id, 'credential_id' => 'cred-2', 'public_key' => 'pk', 'name' => 'Phone', 'counter' => 0]);

        $this->patch('/admin/profile/passkeys/'.$key->id, ['name' => 'Mine now'])->assertNotFound();
        $this->assertSame('Phone', $key->fresh()->name);
    }
}
