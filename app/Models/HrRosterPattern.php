<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrRosterPatternFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's repeating week from a date: for each weekday (1 = Monday to 7 = Sunday) a shift id, "off", or nothing to
 * follow the company's working week and hours. The latest published pattern starting on or before a day applies.
 *
 * @property int $user_id
 * @property CarbonImmutable $starts_on
 * @property array<string, string|null> $week
 * @property CarbonImmutable|null $published_at
 * @property int|null $created_by
 */
class HrRosterPattern extends Model
{
    /** @use HasFactory<HrRosterPatternFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'starts_on' => 'immutable_date',
            'week' => 'array',
            'published_at' => 'immutable_datetime',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What the pattern says for a weekday: a shift id, "off", or null to follow the company. */
    public function for(int $isoWeekday): ?string
    {
        $value = $this->week[(string) $isoWeekday] ?? null;

        return $value === null || $value === '' ? null : (string) $value;
    }
}
