<?php

namespace App\Models;

use Database\Factories\HrRatingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's final performance rating for a year: written when an appraisal cycle closes, or imported by HR for years
 * before the system. Pay review reads it through App\Hr\Performance\Ratings.
 *
 * @property int $id
 * @property int $user_id
 * @property int $year
 * @property float|null $rating
 * @property string $source
 * @property int|null $appraisal_id
 */
class HrRating extends Model
{
    /** @use HasFactory<HrRatingFactory> */
    use HasFactory;

    public const IMPORTED = 'imported';

    public const APPRAISAL = 'appraisal';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'year' => 'integer',
            'rating' => 'float',
            'appraisal_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
