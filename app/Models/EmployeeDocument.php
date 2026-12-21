<?php

namespace App\Models;

use App\Casts\Vaulted;
use App\Hr\DocumentKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeDocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a person's identity or work documents and the day it expires. `alert_stage` is the last expiry warning sent,
 * so each warning goes out once. The document number is encrypted.
 *
 * @property int $user_id
 * @property DocumentKind $kind
 * @property string|null $number
 * @property CarbonImmutable|null $expires_on
 * @property string|null $alert_stage
 * @property string|null $document_id
 */
class EmployeeDocument extends Model
{
    /** @use HasFactory<EmployeeDocumentFactory> */
    use HasFactory;

    /** Days before expiry at which a warning is sent, widest first. */
    public const WARNING_DAYS = [60, 30, 7];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'kind' => DocumentKind::class,
            'number' => Vaulted::class,
            'expires_on' => 'immutable_date',
        ];
    }

    /** The stored scan, when HR uploaded one. @return BelongsTo<Document, $this> */
    public function scan(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Whole days from the given day to the expiry date; negative once it has passed, null with no date. */
    public function daysLeft(CarbonInterface $today): ?int
    {
        return $this->expires_on === null
            ? null
            : (int) CarbonImmutable::parse($today->toDateString())->diffInDays($this->expires_on, false);
    }

    /** The warning it has reached: 'expired', the tightest of WARNING_DAYS it is inside, or null. */
    public function stage(CarbonInterface $today): ?string
    {
        $left = $this->daysLeft($today);

        if ($left === null) {
            return null;
        }

        if ($left < 0) {
            return 'expired';
        }

        $stage = null;

        foreach (self::WARNING_DAYS as $days) {
            if ($left <= $days) {
                $stage = (string) $days;
            }
        }

        return $stage;
    }
}
