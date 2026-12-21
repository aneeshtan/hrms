<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrAttendanceExplanationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's explanation of a day the scanner shows as a missing punch-out, a late arrival, an early leave or an
 * absence, with the times they say are right. Their manager or HR accepts or rejects it; an accepted one shows the
 * day as explained and keeps what the scanner said. The reason can be about health, so it is encrypted.
 *
 * @property int $user_id
 * @property CarbonImmutable $work_date
 * @property string $original_status
 * @property string $reason
 * @property string|null $corrected_in
 * @property string|null $corrected_out
 * @property string $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 */
class HrAttendanceExplanation extends Model
{
    /** @use HasFactory<HrAttendanceExplanationFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::PENDING => 'Waiting', self::ACCEPTED => 'Accepted', self::REJECTED => 'Rejected'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'work_date' => 'immutable_date',
            'reason' => Vaulted::class,
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
