<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrAppraisalCycleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One year's goal setting and appraisal. HR opens it and moves it through its phases in order, from draft to closed.
 * The weights of goals and competencies always add up to 100.
 *
 * @property int $id
 * @property int $year
 * @property string $name
 * @property string $status
 * @property CarbonImmutable|null $goal_setting_from
 * @property CarbonImmutable|null $goal_setting_to
 * @property CarbonImmutable|null $mid_year_from
 * @property CarbonImmutable|null $mid_year_to
 * @property CarbonImmutable|null $self_due_on
 * @property CarbonImmutable|null $manager_due_on
 * @property CarbonImmutable|null $calibration_due_on
 * @property CarbonImmutable $cut_off_on
 * @property int $goal_weight
 * @property int $competency_weight
 * @property list<string> $competencies
 * @property CarbonImmutable|null $closed_at
 */
class HrAppraisalCycle extends Model
{
    /** @use HasFactory<HrAppraisalCycleFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const GOAL_SETTING = 'goal_setting';

    public const MID_YEAR = 'mid_year';

    public const APPRAISAL = 'appraisal';

    public const CALIBRATION = 'calibration';

    public const CLOSED = 'closed';

    /** The phases in the order a cycle moves through them. */
    public const PHASES = [
        self::DRAFT => 'Draft',
        self::GOAL_SETTING => 'Goal setting',
        self::MID_YEAR => 'Mid-year check-in',
        self::APPRAISAL => 'Appraisal',
        self::CALIBRATION => 'Calibration',
        self::CLOSED => 'Closed',
    ];

    public const DEFAULT_COMPETENCIES = ['Customer focus', 'Teamwork', 'Ownership', 'Communication', 'Job knowledge'];

    protected $table = 'hr_appraisal_cycles';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'goal_setting_from' => 'immutable_date',
            'goal_setting_to' => 'immutable_date',
            'mid_year_from' => 'immutable_date',
            'mid_year_to' => 'immutable_date',
            'self_due_on' => 'immutable_date',
            'manager_due_on' => 'immutable_date',
            'calibration_due_on' => 'immutable_date',
            'cut_off_on' => 'immutable_date',
            'goal_weight' => 'integer',
            'competency_weight' => 'integer',
            'competencies' => 'array',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<HrAppraisal, $this> */
    public function appraisals(): HasMany
    {
        return $this->hasMany(HrAppraisal::class, 'cycle_id');
    }

    public function phaseLabel(): string
    {
        return self::PHASES[$this->status] ?? $this->status;
    }

    /** The phase after this one, or null once closed. */
    public function nextPhase(): ?string
    {
        $phases = array_keys(self::PHASES);
        $index = array_search($this->status, $phases, true);

        return $index === false ? null : ($phases[$index + 1] ?? null);
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, [self::DRAFT, self::CLOSED], true);
    }
}
