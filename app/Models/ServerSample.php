<?php

namespace App\Models;

use App\Casts\LocalTime;
use Illuminate\Database\Eloquent\Model;

/** One report of one server: CPU, RAM, the watched disk and temperature, in tenths. */
class ServerSample extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['reported_at' => LocalTime::class];

    /**
     * Drops samples older than the retention of check results, in batches like
     * CheckResult::prune(). Returns how many rows went.
     */
    public static function prune(?int $days = null, int $batch = 500): int
    {
        $cutoff = now()->subDays($days ?? (int) config('pharos.check_result_days'));
        $deleted = 0;

        do {
            $ids = self::query()->where('reported_at', '<', $cutoff)->limit($batch)->pluck('id');
            $deleted += self::whereKey($ids)->delete();
        } while ($ids->count() === $batch);

        return $deleted;
    }
}
