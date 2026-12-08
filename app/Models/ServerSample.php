<?php

namespace App\Models;

use App\Casts\LocalTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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

    /**
     * After two days a minute is detail nobody reads: the 7 and 30 day charts show hours.
     * Each quarter hour then keeps one row with the average of its rows. Returns how many rows went.
     * ponytail: looks back 3 days per daily run; a scheduler stopped longer leaves those days whole
     * until prune() drops them, which only costs space.
     */
    public static function thin(int $afterHours = 48, int $step = 900): int
    {
        $to = now()->subHours($afterHours);
        $window = fn ($query) => $query->where('reported_at', '<', $to)->where('reported_at', '>=', $to->copy()->subDays(3));
        $removed = 0;

        foreach ($window(self::query())->distinct()->pluck('component_id') as $componentId) {
            $rows = $window(self::query()->where('component_id', $componentId))->orderBy('reported_at')->get();
            foreach ($rows->groupBy(fn (self $s) => intdiv($s->reported_at->getTimestamp(), $step)) as $quarter) {
                if ($quarter->count() < 2) {
                    continue;
                }
                $average = fn (string $measure) => ($avg = $quarter->avg($measure)) === null ? null : (int) round($avg);
                DB::transaction(function () use ($quarter, $average, &$removed) {
                    $quarter->first()->update(array_combine(['cpu', 'ram', 'disk', 'temp'], array_map($average, ['cpu', 'ram', 'disk', 'temp'])));
                    $removed += self::whereKey($quarter->slice(1)->pluck('id'))->delete();
                });
            }
        }

        return $removed;
    }
}
