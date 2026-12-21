<?php

namespace App\Models;

use Database\Factories\HrCustomFieldFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An extra field HR adds to staff files, e.g. Emirates ID in the UAE or PF/UAN in India. It can be limited to one
 * country or one company, and marked sensitive so only HR and the person see its value.
 *
 * @property string $label
 * @property string $key
 * @property string $type
 * @property list<string>|null $options
 * @property string|null $country
 * @property int|null $company_id
 * @property bool $is_sensitive
 * @property bool $is_required
 * @property bool $is_active
 * @property int $sort_order
 */
class HrCustomField extends Model
{
    /** @use HasFactory<HrCustomFieldFactory> */
    use HasFactory;

    public const TYPES = ['text' => 'Text', 'number' => 'Number', 'date' => 'Date', 'choice' => 'Choice from a list'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['type' => 'text', 'is_sensitive' => false, 'is_required' => false, 'is_active' => true, 'sort_order' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'company_id' => 'integer',
            'is_sensitive' => 'boolean',
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }
}
