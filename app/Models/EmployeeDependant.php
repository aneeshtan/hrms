<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EmployeeDependantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone who depends on a person on staff. A nominee is the dependant the person names to receive what is owed to
 * them.
 *
 * @property int $user_id
 * @property string $name
 * @property string $relation
 * @property CarbonImmutable|null $date_of_birth
 * @property bool $is_nominee
 */
class EmployeeDependant extends Model
{
    /** @use HasFactory<EmployeeDependantFactory> */
    use HasFactory;

    public const RELATIONS = ['spouse' => 'Spouse', 'child' => 'Child', 'parent' => 'Parent', 'sibling' => 'Sibling', 'other' => 'Other'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'date_of_birth' => 'immutable_date',
            'is_nominee' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
