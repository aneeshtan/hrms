<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One level of calibration confirming or changing an appraisal's overall rating. Never changed once written: together
 * the steps are the rating's history. The reason is encrypted.
 *
 * @property int $id
 * @property int $appraisal_id
 * @property string $level
 * @property int|null $actor_id
 * @property float|null $rating_before
 * @property float|null $rating_after
 * @property string|null $potential
 * @property string|null $reason
 */
class HrCalibrationStep extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'appraisal_id' => 'integer',
            'actor_id' => 'integer',
            'rating_before' => 'float',
            'rating_after' => 'float',
            'reason' => Vaulted::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function changed(): bool
    {
        return $this->rating_before !== $this->rating_after;
    }
}
