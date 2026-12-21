<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step in an asset's history: added, issued to someone, returned, lost or written off, with the date, the
 * condition and who recorded it. Never changed once written.
 *
 * @property int $asset_id
 * @property string $event
 * @property int|null $user_id
 * @property CarbonImmutable $happened_on
 * @property string|null $condition
 * @property string|null $note
 * @property int|null $actor_id
 */
class HrAssetEvent extends Model
{
    public const UPDATED_AT = null;

    public const EVENTS = ['added' => 'Added', 'issued' => 'Issued', 'returned' => 'Returned', 'lost' => 'Lost', 'written_off' => 'Written off'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'asset_id' => 'integer',
            'user_id' => 'integer',
            'happened_on' => 'immutable_date',
            'actor_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> The person it was issued to or taken back from. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
