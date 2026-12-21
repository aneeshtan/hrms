<?php

namespace App\Models;

use App\Casts\Vaulted;
use App\Hr\LetterType;
use Carbon\CarbonImmutable;
use Database\Factories\HrLetterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A letter a person asked HR for. Once issued it has the final text, a reference and a verification code, and never
 * changes again. The text can state a salary, so it is encrypted.
 *
 * @property int $user_id
 * @property LetterType $type
 * @property string|null $addressed_to
 * @property string|null $purpose
 * @property string $status
 * @property string|null $body
 * @property string|null $reference
 * @property string|null $code
 * @property int|null $decided_by
 * @property CarbonImmutable|null $issued_at
 * @property string|null $decision_note
 */
class HrLetter extends Model
{
    /** @use HasFactory<HrLetterFactory> */
    use HasFactory;

    public const REQUESTED = 'requested';

    public const ISSUED = 'issued';

    public const DECLINED = 'declined';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'type' => LetterType::class,
            'body' => Vaulted::class,
            'decided_by' => 'integer',
            'issued_at' => 'immutable_datetime',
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

    public function isIssued(): bool
    {
        return $this->status === self::ISSUED;
    }
}
