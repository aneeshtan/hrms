<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrClockPunchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One clock-in or clock-out a person made from their phone (App\Hr\Attendance\ClockIn). The place is the one the
 * phone gave at that moment, and only then: nothing is tracked between punches. `work_date` and `local_time` are the
 * punch in the time zone of the person's site; a punch after midnight on a night shift belongs to the shift's day.
 *
 * @property int $user_id
 * @property int|null $company_id
 * @property CarbonImmutable $punched_at
 * @property CarbonImmutable $work_date
 * @property string $local_time
 * @property string $direction
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $accuracy_m
 * @property int|null $distance_m
 * @property bool $inside
 * @property bool $anywhere
 * @property string $source
 */
class HrClockPunch extends Model
{
    /** @use HasFactory<HrClockPunchFactory> */
    use HasFactory;

    public const IN = 'in';

    public const OUT = 'out';

    public const MOBILE = 'mobile';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'company_id' => 'integer',
            'punched_at' => 'immutable_datetime',
            'work_date' => 'immutable_date',
            'accuracy_m' => 'integer',
            'distance_m' => 'integer',
            'inside' => 'boolean',
            'anywhere' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
