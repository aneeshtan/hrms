<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrGoalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A goal in a person's appraisal, with its weight in percent. It may hang under one of the manager's goals. The
 * check-in notes and the comments that go with the ratings are encrypted.
 *
 * @property int $id
 * @property int $appraisal_id
 * @property int|null $parent_id
 * @property string $title
 * @property string|null $measure
 * @property int $weight
 * @property CarbonImmutable|null $due_on
 * @property string|null $mid_self_note
 * @property string|null $mid_manager_note
 * @property float|null $self_rating
 * @property string|null $self_comment
 * @property float|null $manager_rating
 * @property string|null $manager_comment
 */
class HrGoal extends Model
{
    /** @use HasFactory<HrGoalFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'appraisal_id' => 'integer',
            'parent_id' => 'integer',
            'weight' => 'integer',
            'due_on' => 'immutable_date',
            'mid_self_note' => Vaulted::class,
            'mid_manager_note' => Vaulted::class,
            'self_rating' => 'float',
            'self_comment' => Vaulted::class,
            'manager_rating' => 'float',
            'manager_comment' => Vaulted::class,
        ];
    }

    /** @return BelongsTo<HrAppraisal, $this> */
    public function appraisal(): BelongsTo
    {
        return $this->belongsTo(HrAppraisal::class, 'appraisal_id');
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }
}
