<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeChangeRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change a person asks for on their own staff file. What they propose is kept as encrypted JSON and reaches the
 * file only when HR approves it, or, for someone in HR, when their reporting manager does.
 *
 * @property int $user_id
 * @property string $kind
 * @property string $proposal
 * @property string $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 */
class EmployeeChangeRequest extends Model
{
    /** @use HasFactory<EmployeeChangeRequestFactory> */
    use HasFactory;

    public const KINDS = ['personal' => 'Personal and contact details', 'bank' => 'Bank details', 'dependant' => 'Dependant', 'job' => 'Job and employment details', 'pay' => 'Pay'];

    /** Asked for only by people in HR, about themselves: everyone else's HR changes directly. */
    public const HR_KINDS = ['job', 'pay'];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::PENDING => 'Waiting', self::APPROVED => 'Approved', self::DECLINED => 'Declined', self::CANCELLED => 'Withdrawn'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'proposal' => Vaulted::class,
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** @return array<string, mixed> What the person proposed, field by field. */
    public function proposed(): array
    {
        $proposal = json_decode((string) $this->proposal, true);

        return is_array($proposal) ? $proposal : [];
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
