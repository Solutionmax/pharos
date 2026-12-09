<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Enums\UserRole;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\LocalTimestamps;
use App\Notifications\ResetAccountPassword;
use App\Services\InstallSettings;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property UserRole $role
 * @property array<int, string>|null $dismissed_notes
 * @property bool $require_two_factor
 * @property string|null $theme
 * @property string|null $timezone
 * @property string $locale
 * @property string $nav_layout
 */
class User extends Authenticatable
{
    use Auditable, LocalTimestamps;
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $auditIgnore = ['totp_secret', 'totp_last_step', 'totp_confirmed_at', 'dismissed_notes', 'theme', 'timezone', 'nav_layout'];

    public const THEMES = ['light', 'system', 'dark'];

    /** Where the admin menu sits: the classic sidebar, or a top bar with the screens of the open section underneath. */
    public const NAV_LAYOUTS = ['sidebar', 'topbar'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'totp_secret' => 'encrypted',
            'totp_confirmed_at' => 'datetime',
            'dismissed_notes' => 'array',
            'require_two_factor' => 'boolean',
            'created_at' => LocalTime::class,
            'updated_at' => LocalTime::class,
        ];
    }

    protected static function booted(): void
    {
        // The account that sets the install up owns it. Without this the setup
        // wizard would hand its own creator an account that cannot manage anything.
        static::creating(function (self $user) {
            $user->role ??= static::count() === 0 ? UserRole::Admin : UserRole::User;
        });
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetAccountPassword($token));
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /** @return BelongsToMany<StatusPage, $this> */
    public function statusPages(): BelongsToMany
    {
        return $this->belongsToMany(StatusPage::class)->withPivot('role');
    }

    public function canAccessPage(int $pageId): bool
    {
        return $this->isAdmin() || $this->activePage($pageId)->exists();
    }

    public function canEditPage(int $pageId): bool
    {
        return $this->isAdmin() || $this->activePage($pageId)->wherePivotIn('role', ['editor', 'admin'])->exists();
    }

    public function canAdministerPage(int $pageId): bool
    {
        return $this->isAdmin() || $this->activePage($pageId)->wherePivot('role', '=', 'admin')->exists();
    }

    /**
     * This account's membership of a page that is not archived. Archiving
     * closes a page for its members (and their API tokens) too; only an
     * installation admin still reaches it, to bring it back or delete it.
     *
     * @return BelongsToMany<StatusPage, $this>
     */
    protected function activePage(int $pageId): BelongsToMany
    {
        return $this->statusPages()->whereKey($pageId)->whereNull('status_pages.archived_at');
    }

    /** @return HasMany<RecoveryCode, $this> */
    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(RecoveryCode::class);
    }

    // ---------- "Good to know" notes ----------

    public function hasDismissed(string $id): bool
    {
        return in_array($id, $this->dismissed_notes ?? [], true);
    }

    public function dismissNote(string $id): void
    {
        if ($this->hasDismissed($id)) {
            return;
        }

        $this->forceFill(['dismissed_notes' => [...($this->dismissed_notes ?? []), $id]])->save();
    }

    public function restoreNote(string $id): void
    {
        $left = array_values(array_filter($this->dismissed_notes ?? [], fn ($n) => $n !== $id));
        $this->forceFill(['dismissed_notes' => $left ?: null])->save();
    }

    public function restoreNotes(): void
    {
        $this->forceFill(['dismissed_notes' => null])->save();
    }

    /**
     * Two factor is asked of this account and not on yet: invited with "turn on
     * two factor first", or an administrator while the installation requires it
     * for administrators (Settings, General).
     */
    public function mustSetUpTwoFactor(): bool
    {
        return $this->twoFactorRequired() && ! $this->hasTwoFactor();
    }

    public function twoFactorRequired(): bool
    {
        return $this->require_two_factor || ($this->isAdmin() && InstallSettings::adminTwoFactorRequired());
    }

    /** A secret that was never confirmed with a real code does not count. */
    public function hasTwoFactor(): bool
    {
        return $this->totp_secret !== null && $this->totp_confirmed_at !== null;
    }
}
