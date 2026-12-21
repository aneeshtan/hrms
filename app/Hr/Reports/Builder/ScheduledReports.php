<?php

namespace App\Hr\Reports\Builder;

use App\Audit\AuditLogger;
use App\Models\HrReportFile;
use App\Models\HrSavedReport;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Saved reports run on their owner's schedule: weekly on a weekday or monthly on a day from 1 to 28. Each run is made
 * for the owner with the owner's scope as it is on the day of the run, written as a private file kept for
 * HrReportFile::KEEP_DAYS days, and the owner gets an HR notice with a link to download it. The notice (and its email,
 * when HR turned email on) carries the link and a row count, never the data. A run missed on its day is made on the
 * next run of the command. Someone who can no longer run reports gets nothing.
 */
final class ScheduledReports
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly ReportRunner $runner,
        private readonly TableFile $files,
        private readonly AuditLogger $audit,
    ) {}

    /** The most recent day on or before today the report was due. */
    public function lastOccurrence(HrSavedReport $report, CarbonImmutable $today): ?CarbonImmutable
    {
        $day = (int) $report->schedule_day;

        return match ($report->schedule_frequency) {
            'weekly' => $today->subDays(($today->dayOfWeekIso - $day + 7) % 7)->startOfDay(),
            'monthly' => $today->day >= $day ? $today->setDay($day)->startOfDay() : $today->startOfMonth()->subMonthNoOverflow()->setDay($day)->startOfDay(),
            default => null,
        };
    }

    public function isDue(HrSavedReport $report, CarbonImmutable $today): bool
    {
        $occurrence = $this->lastOccurrence($report, $today);

        return $occurrence !== null
            && ($report->schedule_since === null || $occurrence->gte($report->schedule_since))
            && ($report->last_run_on === null || $report->last_run_on->lt($occurrence));
    }

    /**
     * Runs every report that is due.
     *
     * @return int How many files were made.
     */
    public function runDue(CarbonImmutable $today): int
    {
        $made = 0;

        HrSavedReport::query()->whereNotNull('schedule_frequency')->with('owner')->orderBy('id')->each(function (HrSavedReport $report) use ($today, &$made): void {
            if ($this->isDue($report, $today) && $this->runOne($report, $today) !== null) {
                $made++;
            }
        });

        return $made;
    }

    /** Runs one report for its owner and tells them it is ready. Null when the owner may no longer run it. */
    public function runOne(HrSavedReport $report, CarbonImmutable $today): ?HrReportFile
    {
        $report->update(['last_run_on' => $today->toDateString()]);
        $owner = $report->owner;

        if ($owner === null) {
            return null;
        }

        $audience = Audience::for($owner);

        if (! $audience->canRun()) {
            return null;
        }

        try {
            $definition = ReportDefinition::parse($report->definition, $this->catalogue, $audience, strict: false);
        } catch (ReportUnavailable) {
            return null;
        }

        $format = $report->schedule_format ?? 'xlsx';
        $path = 'hr-reports/'.$owner->id.'/'.Str::uuid()->toString().'.'.$format;
        $disk = Storage::disk(HrReportFile::DISK);
        $disk->makeDirectory(dirname($path));
        $result = $this->runner->export($definition, $audience);
        $rows = $this->files->write($format, $disk->path($path), [['title' => $report->name, 'columns' => $result->columns, 'rows' => $result->rows]]);

        $file = HrReportFile::query()->create([
            'saved_report_id' => $report->id,
            'owner_id' => $owner->id,
            'name' => $report->name,
            'format' => $format,
            'path' => $path,
            'rows' => $rows,
            'truncated' => $result->truncated,
            'expires_at' => now()->addDays(HrReportFile::KEEP_DAYS),
        ]);

        $this->audit->record('hr_saved_report_run', $owner, 'hr_saved_report', $report->id, null, null, ['rows' => $rows, 'format' => $format, 'file' => $file->id], withoutClient: true);

        $owner->notify(new HrNotice(
            HrNotice::REPORT_READY,
            'Your report "'.$report->name.'" is ready',
            number_format($rows).' '.($rows === 1 ? 'row' : 'rows').' as '.TableFile::FORMATS[$format].'. The file is kept for '.HrReportFile::KEEP_DAYS.' days.'
                .($result->truncated ? ' '.ReportResult::cappedMessage() : ''),
            route('hr.reports.files.download', $file),
        ));

        return $file;
    }

    /**
     * Deletes the files past their keeping time.
     *
     * @return int How many were deleted.
     */
    public function prune(): int
    {
        $deleted = 0;

        HrReportFile::query()->where('expires_at', '<', now())->orderBy('id')->each(function (HrReportFile $file) use (&$deleted): void {
            Storage::disk(HrReportFile::DISK)->delete($file->path);
            $file->delete();
            $deleted++;
        });

        return $deleted;
    }
}
