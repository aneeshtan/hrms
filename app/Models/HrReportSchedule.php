<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrReportScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An HR report sent on a schedule: the people listed get a notice in their bell, once a week or once a month, with a
 * link that opens the report for that period.
 *
 * @property string $report_key
 * @property string $frequency
 * @property list<int> $recipient_ids
 * @property CarbonImmutable|null $last_sent_on
 * @property int|null $created_by
 */
class HrReportSchedule extends Model
{
    /** @use HasFactory<HrReportScheduleFactory> */
    use HasFactory;

    /** The reports that can be scheduled, with the part of the Reports page each one opens. */
    public const REPORTS = [
        'monthly_headcount' => ['label' => 'Monthly headcount', 'anchor' => 'headcount'],
        'joiners_leavers' => ['label' => 'Joiners and leavers', 'anchor' => 'movement'],
        'expiring_documents' => ['label' => 'Expiring documents', 'anchor' => 'documents'],
    ];

    public const FREQUENCIES = ['weekly' => 'Every week', 'monthly' => 'Every month'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'recipient_ids' => 'array',
            'last_sent_on' => 'immutable_date',
            'created_by' => 'integer',
        ];
    }

    public function label(): string
    {
        return self::REPORTS[$this->report_key]['label'] ?? $this->report_key;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
