<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrSavedReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A report someone built on the Reports page: one dataset with the columns, filters, grouping and sort they chose. The
 * definition holds only keys from the report catalogue (App\Hr\Reports\Builder\Catalogue), never SQL, and whoever opens
 * the report gets the rows of the people they may see, never the owner's.
 *
 * @property string $name
 * @property string $dataset
 * @property array<string, mixed> $definition
 * @property int $owner_id
 * @property bool $shared
 * @property bool $pinned
 * @property string|null $schedule_frequency
 * @property int|null $schedule_day
 * @property string|null $schedule_format
 * @property CarbonImmutable|null $schedule_since
 * @property CarbonImmutable|null $last_run_on
 */
class HrSavedReport extends Model
{
    /** @use HasFactory<HrSavedReportFactory> */
    use HasFactory;

    public const FREQUENCIES = ['weekly' => 'Every week', 'monthly' => 'Every month'];

    public const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public const FORMATS = ['xlsx' => 'Excel', 'csv' => 'CSV'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'definition' => 'array',
            'owner_id' => 'integer',
            'shared' => 'boolean',
            'pinned' => 'boolean',
            'schedule_day' => 'integer',
            'schedule_since' => 'immutable_date',
            'last_run_on' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<HrReportFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(HrReportFile::class, 'saved_report_id');
    }

    public function isScheduled(): bool
    {
        return $this->schedule_frequency !== null;
    }

    /** "Every Monday", "Every month on the 3rd". */
    public function scheduleLabel(): string
    {
        if ($this->schedule_frequency === 'weekly') {
            return 'Every '.(self::WEEKDAYS[(int) $this->schedule_day] ?? 'week');
        }

        if ($this->schedule_frequency === 'monthly') {
            $day = (int) $this->schedule_day;

            return 'Every month on the '.$day.match (true) {
                in_array($day % 100, [11, 12, 13], true) => 'th',
                $day % 10 === 1 => 'st',
                $day % 10 === 2 => 'nd',
                $day % 10 === 3 => 'rd',
                default => 'th',
            };
        }

        return 'Not scheduled';
    }
}
