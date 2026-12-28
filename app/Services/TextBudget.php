<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Mail\TextLimitMail;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The monthly limit of a page. Every text is counted before it goes, in one
 * statement, so runs beside each other cannot pass the limit together; what
 * Twilio refused is given back. The month is a calendar month in UTC.
 */
class TextBudget
{
    /** With sign ups open, this much of the limit is kept for the people an administrator added. */
    public const KEPT = 50;

    /** Counts one text. The month it was counted in, or null when there is no room. */
    public function take(bool $chosen, bool $code = false): ?string
    {
        $month = $this->month();
        $room = TextChannel::limit() - ($chosen ? 0 : self::kept());
        $this->row($month);
        $free = $this->rows()->where('month', $month)->where('used', '<', $room);
        // Anyone can ask for a code: at most half of the room goes to them, the rest is for who did sign up.
        $counted = $code
            ? (clone $free)->where('codes', '<', max(1, intdiv($room, 2)))->increment('used', 1, ['codes' => DB::raw('codes + 1')])
            : (clone $free)->increment('used');
        if ($counted === 1) {
            return $month;
        }
        if ($code && $free->exists()) {
            return null;
        }
        $this->rows()->where('month', $month)->whereNull('reached_at')->update(['reached_at' => now()]);
        if ($room === TextChannel::limit()) {
            // Nothing is left for anyone: news of its own, also after the mail about the sign ups.
            $this->rows()->where('month', $month)->whereNull('full_at')->update(['full_at' => now(), 'mailed_at' => null]);
        }

        return null;
    }

    /** Gives a text back that did not go out. */
    public function give(string $month, bool $code = false): void
    {
        if ($code) {
            $this->rows()->where('month', $month)->where('codes', '>', 0)->decrement('codes');
        }
        $this->rows()->where('month', $month)->where('used', '>', 0)->decrement('used');
    }

    public function used(): int
    {
        return (int) $this->rows()->where('month', $this->month())->value('used');
    }

    /** The last 50 of the limit, or half of one below 100: a small limit must not close the sign ups. */
    public static function kept(): int
    {
        return TextChannel::everyone() ? min(self::KEPT, intdiv(TextChannel::limit(), 2)) : 0;
    }

    /** Another limit is another moment to reach it, and to say so. */
    public function reopen(): void
    {
        $this->rows()->where('month', $this->month())->update(['reached_at' => null, 'full_at' => null, 'mailed_at' => null]);
    }

    /** An email to the administrators of each page that reached its limit this month, and one when the kept texts are gone too. */
    public function mailAdministrators(): void
    {
        $due = DB::table('text_usage')->where('month', $this->month())->whereNotNull('reached_at')->whereNull('mailed_at')->pluck('status_page_id', 'id');

        foreach ($due as $id => $pageId) {
            app(PageContext::class)->run((int) $pageId, fn () => $this->mail((int) $id, (int) $pageId));
        }
    }

    private function mail(int $id, int $pageId): void
    {
        $row = DB::table('text_usage')->where('id', $id);
        // Claimed first, as a text is: two runs must not both tell them.
        if (! app(MailConfig::class)->configured() || (clone $row)->whereNull('mailed_at')->update(['mailed_at' => now()]) !== 1) {
            return;
        }

        $kept = (clone $row)->value('full_at') === null ? self::kept() : 0;
        $sent = 0;
        foreach (User::query()->where('role', UserRole::Admin)->orWhereHas('statusPages', fn ($q) => $q->whereKey($pageId)->where('status_page_user.role', 'admin'))->pluck('email') as $email) {
            try {
                app(MailConfig::class)->sendTo($email, new TextLimitMail(TextChannel::limit(), $kept));
                $sent++;
            } catch (\Throwable $e) {
                Log::error('Text limit mail failed', ['page' => $pageId, 'error' => $e->getMessage()]);
            }
        }
        if ($sent === 0) {
            // Nobody was told, so the next run tries again.
            $row->update(['mailed_at' => null]);
        }
    }

    private function row(string $month): void
    {
        DB::table('text_usage')->insertOrIgnore(['status_page_id' => app(PageContext::class)->id(), 'month' => $month, 'used' => 0]);
    }

    private function rows(): Builder
    {
        return DB::table('text_usage')->where('status_page_id', app(PageContext::class)->id());
    }

    private function month(): string
    {
        return now()->utc()->format('Y-m');
    }
}
