<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrAttendanceDayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the door scanner reported for one scanner User ID on one day. `user_id` is empty until HR links the scanner ID
 * to a person. A later export of the same day replaces the row. Overtime from the scanner is only claimed until the
 * person's manager approves some or all of it (`overtime_approved_minutes`).
 *
 * @property int|null $user_id
 * @property string $scanner_user_id
 * @property CarbonImmutable $work_date
 * @property string|null $first_in
 * @property string|null $last_out
 * @property int $regular_minutes
 * @property int $overtime_minutes
 * @property int $total_minutes
 * @property string|null $scanner_exceptions
 * @property string|null $scanner_leave
 * @property string $source
 * @property CarbonImmutable|null $imported_at
 * @property int|null $import_id
 * @property int|null $overtime_approved_minutes
 * @property int|null $overtime_decided_by
 * @property CarbonImmutable|null $overtime_decided_at
 */
class HrAttendanceDay extends Model
{
    /** @use HasFactory<HrAttendanceDayFactory> */
    use HasFactory;

    /** The scanner's own values, compared to decide whether a re-import changed a row. */
    public const SCANNER_FIELDS = ['first_in', 'last_out', 'regular_minutes', 'overtime_minutes', 'total_minutes', 'scanner_exceptions', 'scanner_leave'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'work_date' => 'immutable_date',
            'regular_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'total_minutes' => 'integer',
            'imported_at' => 'immutable_datetime',
            'import_id' => 'integer',
            'overtime_approved_minutes' => 'integer',
            'overtime_decided_by' => 'integer',
            'overtime_decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function overtimeDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'overtime_decided_by');
    }
}
