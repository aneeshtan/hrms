<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrLeaveImportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One file of past leave HR loaded: how many requests, people and days it made, and, once undone, who undid it.
 *
 * @property int|null $imported_by
 * @property int $requests
 * @property int $people
 * @property float $days
 * @property string|null $file_name
 * @property int|null $undone_by
 * @property CarbonImmutable|null $undone_at
 * @property CarbonImmutable $created_at
 */
class HrLeaveImport extends Model
{
    /** @use HasFactory<HrLeaveImportFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'imported_by' => 'integer',
            'requests' => 'integer',
            'people' => 'integer',
            'days' => 'float',
            'undone_by' => 'integer',
            'undone_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /** @return BelongsTo<User, $this> */
    public function undoer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'leave_import_id');
    }
}
