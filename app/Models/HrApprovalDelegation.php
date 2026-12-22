<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrApprovalDelegationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "While I am away, this colleague decides for me": the delegate also decides what waits for the delegator at a
 * manager step, every day from `starts_on` to `ends_on`, until it is ended early (App\Hr\Approvals\Delegations).
 *
 * @property int $delegator_id
 * @property int $delegate_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string|null $note
 * @property int|null $created_by
 * @property CarbonImmutable|null $ended_at
 * @property int|null $ended_by
 */
class HrApprovalDelegation extends Model
{
    /** @use HasFactory<HrApprovalDelegationFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'delegator_id' => 'integer',
            'delegate_id' => 'integer',
            'leave_request_id' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'created_by' => 'integer',
            'ended_at' => 'immutable_datetime',
            'ended_by' => 'integer',
        ];
    }

    /**
     * In force on the day: it has started, not run out and not been ended.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActiveOn(Builder $query, CarbonImmutable $day): void
    {
        $query->whereNull('ended_at')
            ->whereDate('starts_on', '<=', $day->toDateString())
            ->whereDate('ends_on', '>=', $day->toDateString());
    }

    /**
     * In force on the day or later: not run out and not ended.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrentOrComing(Builder $query, CarbonImmutable $day): void
    {
        $query->whereNull('ended_at')->whereDate('ends_on', '>=', $day->toDateString());
    }

    public function isActiveOn(CarbonImmutable $day): bool
    {
        return $this->ended_at === null && ! $this->starts_on->greaterThan($day) && ! $this->ends_on->lessThan($day);
    }

    /** @return BelongsTo<User, $this> */
    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegator_id');
    }

    /** @return BelongsTo<User, $this> */
    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
