<?php

namespace App\Models;

use App\Casts\Vaulted;
use Database\Factories\HrAwardNominationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A colleague put forward for a peer award. HR validates or rejects it, and may mark a validated one as a winner. The
 * reason is about a person's work, so it is encrypted.
 *
 * @property int $id
 * @property int $window_id
 * @property int $nominator_id
 * @property int $nominee_id
 * @property string $reason
 * @property string $status
 * @property bool $is_winner
 * @property Carbon|null $decided_at
 */
class HrAwardNomination extends Model
{
    /** @use HasFactory<HrAwardNominationFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const VALIDATED = 'validated';

    public const REJECTED = 'rejected';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'window_id' => 'integer',
            'nominator_id' => 'integer',
            'nominee_id' => 'integer',
            'reason' => Vaulted::class,
            'is_winner' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<HrAwardWindow, $this> */
    public function window(): BelongsTo
    {
        return $this->belongsTo(HrAwardWindow::class, 'window_id');
    }

    /** @return BelongsTo<User, $this> */
    public function nominator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nominator_id');
    }

    /** @return BelongsTo<User, $this> */
    public function nominee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nominee_id');
    }

    /** A certificate exists only for a validated nomination HR marked as a winner. */
    public function hasCertificate(): bool
    {
        return $this->status === self::VALIDATED && $this->is_winner;
    }
}
