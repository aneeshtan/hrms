<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrAppraisalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One person's goals and appraisal in one cycle. Goals are drafted, sent to the manager and approved; then the person
 * and the manager rate each goal and competency; the manager's ratings give the overall rating, which calibration may
 * change level by level. The final rating is fixed when the cycle closes. The manager's return comment is encrypted.
 *
 * @property int $id
 * @property int $cycle_id
 * @property int $user_id
 * @property string $goals_status
 * @property string|null $goals_comment
 * @property CarbonImmutable|null $goals_approved_at
 * @property CarbonImmutable|null $self_submitted_at
 * @property CarbonImmutable|null $manager_submitted_at
 * @property int|null $manager_rated_by
 * @property float|null $overall_rating
 * @property float|null $calibrated_rating
 * @property string|null $calibration_level
 * @property string|null $potential
 * @property CarbonImmutable|null $hr_confirmed_at
 * @property int|null $hr_confirmed_by
 * @property float|null $final_rating
 * @property string|null $pip_decision
 * @property int|null $pip_decided_by
 * @property list<string>|null $reminders_sent
 */
class HrAppraisal extends Model
{
    /** @use HasFactory<HrAppraisalFactory> */
    use HasFactory;

    public const GOALS_DRAFT = 'draft';

    public const GOALS_SUBMITTED = 'submitted';

    public const GOALS_APPROVED = 'approved';

    public const GOALS_RETURNED = 'returned';

    public const GOAL_STATUSES = [
        self::GOALS_DRAFT => 'Being drafted',
        self::GOALS_SUBMITTED => 'Waiting for the manager',
        self::GOALS_APPROVED => 'Approved',
        self::GOALS_RETURNED => 'Returned for changes',
    ];

    public const POTENTIALS = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'cycle_id' => 'integer',
            'user_id' => 'integer',
            'goals_comment' => Vaulted::class,
            'goals_approved_at' => 'immutable_datetime',
            'self_submitted_at' => 'immutable_datetime',
            'manager_submitted_at' => 'immutable_datetime',
            'manager_rated_by' => 'integer',
            'overall_rating' => 'float',
            'calibrated_rating' => 'float',
            'hr_confirmed_at' => 'immutable_datetime',
            'hr_confirmed_by' => 'integer',
            'final_rating' => 'float',
            'pip_decided_by' => 'integer',
            'reminders_sent' => 'array',
        ];
    }

    /** @return BelongsTo<HrAppraisalCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(HrAppraisalCycle::class, 'cycle_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<HrGoal, $this> */
    public function goals(): HasMany
    {
        return $this->hasMany(HrGoal::class, 'appraisal_id')->orderBy('id');
    }

    /** @return HasMany<HrAppraisalCompetency, $this> */
    public function competencies(): HasMany
    {
        return $this->hasMany(HrAppraisalCompetency::class, 'appraisal_id')->orderBy('id');
    }

    /** @return HasMany<HrCalibrationStep, $this> */
    public function calibrationSteps(): HasMany
    {
        return $this->hasMany(HrCalibrationStep::class, 'appraisal_id')->orderBy('id');
    }

    /** @return HasOne<HrPip, $this> */
    public function pip(): HasOne
    {
        return $this->hasOne(HrPip::class, 'appraisal_id')->latestOfMany();
    }

    /** The rating as it stands: the final one once the cycle closed, else the calibrated one. */
    public function currentRating(): ?float
    {
        return $this->final_rating ?? $this->calibrated_rating;
    }

    public function goalsLocked(): bool
    {
        return in_array($this->goals_status, [self::GOALS_SUBMITTED, self::GOALS_APPROVED], true);
    }
}
