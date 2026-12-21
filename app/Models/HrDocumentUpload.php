<?php

namespace App\Models;

use App\Casts\Vaulted;
use App\Hr\DocumentKind;
use Carbon\CarbonImmutable;
use Database\Factories\HrDocumentUploadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff document scan HR uploaded in bulk, waiting to be filed on a person's record. The scan is already checked
 * and kept in the private document store; the person, kind and expiry date are read from the file name and can be
 * corrected before filing. The document number is encrypted.
 *
 * @property string $batch
 * @property int|null $uploaded_by
 * @property string $document_id
 * @property int|null $user_id
 * @property DocumentKind $kind
 * @property string|null $number
 * @property CarbonImmutable|null $expires_on
 * @property string|null $note
 * @property CarbonImmutable $created_at
 */
class HrDocumentUpload extends Model
{
    /** @use HasFactory<HrDocumentUploadFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'uploaded_by' => 'integer',
            'user_id' => 'integer',
            'kind' => DocumentKind::class,
            'number' => Vaulted::class,
            'expires_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** The person the scan looks to belong to. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
