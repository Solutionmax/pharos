<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStatusPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * People who get texts, together under a name the administrator gave them.
 *
 * @property int $id
 * @property string $name
 */
class TextGroup extends Model
{
    use BelongsToStatusPage;

    protected $guarded = [];

    /** @return HasMany<TextRecipient, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(TextRecipient::class)->orderBy('id');
    }
}
