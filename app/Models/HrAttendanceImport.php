<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrAttendanceImportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One door scanner report file read into attendance: who sent it (a person on the Attendance page, or a bot
 * with a machine token), what was read and what each row did. `error_report` holds the rejected lines and the scanner
 * IDs not yet linked to anyone, with the name and department the file gave them; it is the only place a name is kept.
 * `digest_for` is the day whose daily digest this import sent.
 *
 * @property int|null $user_id
 * @property int|null $machine_token_id
 * @property string $source
 * @property string $file_name
 * @property int $rows_read
 * @property int $rows_created
 * @property int $rows_updated
 * @property int $rows_unchanged
 * @property int $rows_rejected
 * @property array{errors?: list<array{line: int, message: string}>, unmatched?: array<string, array{name: string, department: string}>}|null $error_report
 * @property CarbonImmutable|null $digest_for
 * @property CarbonImmutable $created_at
 */
class HrAttendanceImport extends Model
{
    /** @use HasFactory<HrAttendanceImportFactory> */
    use HasFactory;

    public const UPLOAD = 'upload';

    public const API = 'api';

    /** An attendance file in any layout, read by the columns HR chose (App\Hr\Attendance\AttendanceFileImport). */
    public const FILE = 'file';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'machine_token_id' => 'integer',
            'rows_read' => 'integer',
            'rows_created' => 'integer',
            'rows_updated' => 'integer',
            'rows_unchanged' => 'integer',
            'rows_rejected' => 'integer',
            'error_report' => 'array',
            'digest_for' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return list<array{line: int, message: string}> */
    public function errors(): array
    {
        return array_values($this->error_report['errors'] ?? []);
    }

    /** @return array<string, array{name: string, department: string}> */
    public function unmatched(): array
    {
        return $this->error_report['unmatched'] ?? [];
    }
}
