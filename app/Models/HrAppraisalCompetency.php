<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A competency rated in one appraisal, by the person and by the manager. The comments are encrypted.
 *
 * @property int $id
 * @property int $appraisal_id
 * @property string $name
 * @property float|null $self_rating
 * @property string|null $self_comment
 * @property float|null $manager_rating
 * @property string|null $manager_comment
 */
class HrAppraisalCompetency extends Model
{
    protected $table = 'hr_appraisal_competencies';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'appraisal_id' => 'integer',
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
}
