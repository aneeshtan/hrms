<?php

namespace App\Models;

use App\Casts\Vaulted;
use App\Hr\DocumentKind;
use Carbon\CarbonImmutable;
use Database\Factories\HrDocumentSubmissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff document a person sent in themselves, waiting for HR to check it against the scan. Approving it files the
 * document on the person's record exactly as an HR upload does; declining it leaves the record as it was. The document
 * number is encrypted.
 *
 * @property int $user_id
 * @property DocumentKind $kind
 * @property string|null $number
 * @property CarbonImmutable|null $expires_on
 * @property string $document_id
 * @property string $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $reason
 * @property CarbonImmutable $created_at
 */
class HrDocumentSubmission extends Model
{
    /** @use HasFactory<HrDocumentSubmissionFactory> */
    use HasFactory;

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'kind' => DocumentKind::class,
            'number' => Vaulted::class,
            'expires_on' => 'immutable_date',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Document, $this> */
    public function scan(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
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
