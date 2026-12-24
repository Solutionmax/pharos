<?php

namespace App\Models;

use App\Casts\LocalTime;
use App\Support\Bytes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One remote backup: where it is while it runs, how it ended afterwards. */
class BackupRun extends Model
{
    /** How long the list of a destination looks back. */
    public const KEEP_DAYS = 90;

    /** Rows stay longer than the list shows them: a run knows the name of its backup, and that is how it is removed. */
    private const FORGET_DAYS = 120;

    /** The lock of RemoteBackup lasts this long: a run without an end after it was cut off. */
    public const MAX_SECONDS = 600;

    /** step => [percent done when it starts, percent it takes] */
    private const STEPS = ['archive' => [0, 12], 'encrypt' => [12, 10], 'upload' => [22, 48], 'check' => [70, 30]];

    protected $guarded = [];

    protected $casts = ['nightly' => 'boolean', 'encrypted' => 'boolean', 'bytes_done' => 'integer', 'bytes_total' => 'integer', 'removed' => 'integer', 'not_removed' => 'integer', 'started_at' => LocalTime::class, 'finished_at' => LocalTime::class, 'removed_at' => LocalTime::class];

    private float $told = 0;

    public static function begin(BackupDestination $destination, bool $nightly, bool $encrypted): self
    {
        self::where('started_at', '<', now()->subDays(self::FORGET_DAYS))->delete();

        return self::create(['backup_destination_id' => $destination->getKey(), 'nightly' => $nightly, 'encrypted' => $encrypted, 'step' => 'archive', 'started_at' => now()]);
    }

    /** @param Builder<self> $query */
    public function scopeRunning(Builder $query): void
    {
        $query->whereNull('finished_at')->where('started_at', '>', now()->subSeconds(self::MAX_SECONDS));
    }

    public function isRunning(): bool
    {
        return $this->finished_at === null && $this->started_at->gt(now()->subSeconds(self::MAX_SECONDS));
    }

    public function arrived(): bool
    {
        return $this->finished_at !== null && $this->error === null;
    }

    public function step(string $step, ?int $total = null): void
    {
        $this->told = 0;
        $this->tell(['step' => $step, 'bytes_done' => 0, 'bytes_total' => $total]);
    }

    /** Bytes over the line so far in this step; the transfer calls this for every packet. */
    public function moved(int $bytes): void
    {
        if (microtime(true) - $this->told < 0.5) {
            return;
        }
        $this->told = microtime(true);
        $this->tell(['bytes_done' => min($bytes, $this->bytes_total ?? $bytes)]);
    }

    /** The backup is at the destination, checked, under this name. */
    public function landed(string $file): void
    {
        $this->tell(['file' => $file]);
    }

    /** @param list<string> $gone the older backups this run removed; $left would not go */
    public function tidied(array $gone, int $left): void
    {
        $this->tell(['removed' => count($gone), 'not_removed' => $left]);
        rescue(fn () => self::where('backup_destination_id', $this->backup_destination_id)->whereIn('file', $gone)->update(['removed_at' => now()]));
    }

    public function finish(?string $error = null): void
    {
        $this->tell(['finished_at' => now(), 'error' => $error] + ($error === null ? ['bytes_done' => $this->bytes_total ?? 0] : []));
    }

    /** A screen that lags is no reason to lose the backup. */
    private function tell(array $values): void
    {
        rescue(fn () => $this->update($values));
    }

    public function reason(): ?string
    {
        return $this->finished_at === null
            ? __('No result was recorded. The server may have stopped, or this database came out of a backup.')
            : $this->error;
    }

    public function took(): string
    {
        $seconds = (int) max(1, round($this->started_at->diffInSeconds($this->finished_at ?? $this->started_at, true)));

        return $seconds < 100 ? __(':n s', ['n' => $seconds]) : __(':n min', ['n' => (int) round($seconds / 60)]);
    }

    /** How old the backup was when it was removed. */
    public function lasted(): int
    {
        return (int) $this->started_at->diffInDays($this->removed_at ?? now(), true);
    }

    /** @return array<string, string> step => name; without a passphrase nothing is encrypted */
    public static function steps(bool $encrypted): array
    {
        return ['archive' => __('Archive')] + ($encrypted ? ['encrypt' => __('Encrypt')] : []) + ['upload' => __('Upload'), 'check' => __('Check the copy')];
    }

    /**
     * The state Back up now starts from, before the server has said anything.
     *
     * @return array{names: list<string>, step: int, part: null, percent: int, title: string, seconds: int}
     */
    public static function start(bool $encrypted): array
    {
        return ['names' => array_values(self::steps($encrypted)), 'step' => 0, 'part' => null, 'percent' => 0, 'title' => __('Making the archive'), 'seconds' => 0];
    }

    /**
     * What the screen draws, the first time and at every poll. Making the archive and
     * encrypting it cannot say how far they are, so part is null there and the bar only moves.
     *
     * @return array{names: list<string>, step: int, part: float|null, percent: int, title: string, seconds: int}
     */
    public function progress(): array
    {
        $part = $this->bytes_total ? $this->bytes_done / $this->bytes_total : null;
        [$from, $share] = self::STEPS[$this->step] ?? [0, 0];
        $size = ['done' => Bytes::human($this->bytes_done), 'total' => Bytes::human((int) $this->bytes_total)];

        $steps = self::steps($this->encrypted);

        return [
            'names' => array_values($steps),
            'step' => (int) array_search($this->step, array_keys($steps), true),
            'part' => $part,
            'percent' => (int) round($from + $share * ($part ?? 0)),
            'title' => match ($this->step) {
                'encrypt' => __('Encrypting'),
                'upload' => __('Uploading, :done of :total', $size),
                'check' => __('Checking the copy, :done of :total', $size),
                default => __('Making the archive'),
            },
            'seconds' => (int) $this->started_at->diffInSeconds($this->finished_at ?? now(), true),
        ];
    }
}
