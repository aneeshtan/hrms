<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A candidate put forward for an approved requisition, moving from new to hired or out.
 *
 * @property int $candidate_id
 * @property int $requisition_id
 * @property string $stage
 * @property CarbonImmutable|null $stage_changed_at
 * @property int|null $hired_user_id
 * @property int|null $created_by
 */
class HrApplication extends Model
{
    /** @use HasFactory<HrApplicationFactory> */
    use HasFactory;

    public const STAGES = [
        'new' => 'New',
        'screening' => 'Screening',
        'interview' => 'Interview',
        'offer' => 'Offer',
        'hired' => 'Hired',
        'rejected' => 'Rejected',
        'withdrawn' => 'Withdrawn',
    ];

    /** Stages an application does not leave. */
    public const FINAL_STAGES = ['hired', 'rejected', 'withdrawn'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'candidate_id' => 'integer',
            'requisition_id' => 'integer',
            'stage_changed_at' => 'immutable_datetime',
            'hired_user_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function isFinal(): bool
    {
        return in_array($this->stage, self::FINAL_STAGES, true);
    }

    public function stageLabel(): string
    {
        return self::STAGES[$this->stage] ?? $this->stage;
    }

    public function stagePill(): string
    {
        return match ($this->stage) {
            'hired' => 'pill-green',
            'offer', 'interview' => 'pill-blue',
            'rejected', 'withdrawn' => 'pill-gray',
            default => 'pill-amber',
        };
    }

    /** @return BelongsTo<HrCandidate, $this> */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(HrCandidate::class, 'candidate_id');
    }

    /** @return BelongsTo<HrRequisition, $this> */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(HrRequisition::class, 'requisition_id');
    }

    /** @return BelongsTo<User, $this> */
    public function hiredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hired_user_id');
    }

    /** @return HasMany<HrApplicationStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(HrApplicationStage::class, 'application_id')->orderBy('id');
    }

    /** @return HasMany<HrInterview, $this> */
    public function interviews(): HasMany
    {
        return $this->hasMany(HrInterview::class, 'application_id')->orderBy('scheduled_at');
    }

    /** @return HasMany<HrOffer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(HrOffer::class, 'application_id')->orderByDesc('id');
    }

    /** @return HasOne<HrReferralReward, $this> */
    public function referralReward(): HasOne
    {
        return $this->hasOne(HrReferralReward::class, 'application_id');
    }
}
