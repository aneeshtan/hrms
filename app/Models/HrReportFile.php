<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrReportFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The result of a scheduled report run, kept as a private file for its owner to download for a few days. Only the
 * owner may download it, and only while they can still read reports.
 *
 * @property int|null $saved_report_id
 * @property int $owner_id
 * @property string $name
 * @property string $format
 * @property string $path
 * @property int $rows
 * @property bool $truncated
 * @property CarbonImmutable $expires_at
 */
class HrReportFile extends Model
{
    /** @use HasFactory<HrReportFileFactory> */
    use HasFactory;

    /** The private disk the files are written to; never served by URL. */
    public const DISK = 'local';

    /** How many days a file is kept. */
    public const KEEP_DAYS = 14;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'saved_report_id' => 'integer',
            'owner_id' => 'integer',
            'rows' => 'integer',
            'truncated' => 'boolean',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HrSavedReport, $this> */
    public function savedReport(): BelongsTo
    {
        return $this->belongsTo(HrSavedReport::class, 'saved_report_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /** The file name offered when downloading. */
    public function downloadName(): string
    {
        $base = trim((string) preg_replace('/[^A-Za-z0-9 _-]+/', '', $this->name)) ?: 'report';

        return str_replace(' ', '-', strtolower($base)).'-'.$this->created_at?->format('Y-m-d').'.'.$this->format;
    }
}
