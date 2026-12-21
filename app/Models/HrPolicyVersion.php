<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrPolicyVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a policy: its label, the day it takes effect and the PDF in the private document store. Older
 * versions stay as history.
 *
 * @property int $hr_policy_id
 * @property string $version_label
 * @property CarbonImmutable $effective_on
 * @property string|null $document_id
 * @property int|null $created_by
 */
class HrPolicyVersion extends Model
{
    /** @use HasFactory<HrPolicyVersionFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_policy_id' => 'integer',
            'effective_on' => 'immutable_date',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<HrPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(HrPolicy::class, 'hr_policy_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
