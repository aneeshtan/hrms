<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one person's staff file holds in one of the extra fields HR defined. The value is encrypted.
 *
 * @property int $user_id
 * @property int $field_id
 * @property string|null $value
 */
class EmployeeCustomValue extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'field_id' => 'integer',
            'value' => Vaulted::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrCustomField, $this> */
    public function field(): BelongsTo
    {
        return $this->belongsTo(HrCustomField::class, 'field_id');
    }
}
