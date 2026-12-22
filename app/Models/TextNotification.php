<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStatusPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One text to one person: waiting while started_at is empty, and from then on
 * never sent by another run.
 *
 * @property int $id
 * @property int $status_page_id
 * @property int $attempts
 * @property string $kind
 */
class TextNotification extends Model
{
    use BelongsToStatusPage;

    public const REPORTED = 'reported';

    public const RESOLVED = 'resolved';

    public const WELCOME = 'welcome';

    protected $guarded = [];

    protected $casts = ['attempts' => 'integer', 'started_at' => 'datetime', 'sent_at' => 'datetime'];

    /** @return BelongsTo<TextRecipient, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(TextRecipient::class, 'text_recipient_id');
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }
}
