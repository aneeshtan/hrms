<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrRosterDayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One day of a person's roster set by hand, over their weekly pattern. `published` is what counts: a shift id or
 * "off". `draft` is a change not published yet: a shift id, "off", or "clear" to go back to the pattern.
 *
 * @property int $user_id
 * @property CarbonImmutable $work_date
 * @property string|null $draft
 * @property string|null $published
 * @property CarbonImmutable|null $published_at
 * @property int|null $updated_by
 */
class HrRosterDay extends Model
{
    /** @use HasFactory<HrRosterDayFactory> */
    use HasFactory;

    public const OFF = 'off';

    public const CLEAR = 'clear';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'work_date' => 'immutable_date',
            'published_at' => 'immutable_datetime',
            'updated_by' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What the day shows on the roster: the draft when there is one, else what is published. */
    public function showing(): ?string
    {
        if ($this->draft === self::CLEAR) {
            return null;
        }

        return $this->draft ?? $this->published;
    }
}
