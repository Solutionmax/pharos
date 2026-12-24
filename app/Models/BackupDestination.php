<?php

namespace App\Models;

use App\Casts\LocalTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BackupDestination extends Model
{
    protected $guarded = [];

    protected $hidden = ['credentials', 'configuration'];

    protected $casts = ['configuration' => 'array', 'credentials' => 'encrypted:array', 'enabled' => 'boolean', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime', 'tested_at' => LocalTime::class, 'test_ms' => 'integer', 'stored_count' => 'integer', 'stored_bytes' => 'integer', 'stored_dates' => 'array', 'keep_days' => 'integer', 'keep_since' => 'datetime', 'keep_older' => 'boolean'];

    /** @return HasMany<BackupRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }
}
