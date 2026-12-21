<?php

namespace App\Hr\Reports\Builder;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\LeaveDenied;
use App\Models\HrReportFile;
use App\Models\HrSavedReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Reports people save on the Reports page. A report is private to its owner unless they share it; a shared report is
 * listed for people who read HR records over part of the same group (scopes that share a company, or either reading
 * the whole group). Sharing lends the layout only: whoever opens a report gets the rows of their own scope.
 *
 * Only the owner edits, deletes, pins or schedules a report; anyone who may open one can duplicate it as their own.
 * Every change is written to the audit log.
 */
final class SavedReports
{
    /** How many reports one person may keep. */
    public const MAX_PER_OWNER = 100;

    /** @var array<int, Scope> */
    private array $scopes = [];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrScopes $hrScopes,
    ) {}

    /**
     * The reports this person may open: their own, then those shared with them, by name.
     *
     * @return array{own: Collection<int, HrSavedReport>, shared: Collection<int, HrSavedReport>}
     */
    public function listFor(User $actor): array
    {
        $own = HrSavedReport::query()->where('owner_id', $actor->id)->orderBy('name')->orderBy('id')->get();
        $shared = $this->hrScopes->visible($actor)->isEmpty() ? collect() : HrSavedReport::query()
            ->where('shared', true)
            ->where('owner_id', '!=', $actor->id)
            ->with('owner:id,name,role,is_active')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->filter(fn (HrSavedReport $report): bool => $this->canOpen($report, $actor))
            ->values();

        return ['own' => $own, 'shared' => $shared];
    }

    public function canOpen(HrSavedReport $report, User $actor): bool
    {
        if ($report->owner_id === $actor->id) {
            return true;
        }

        if (! $report->shared || $report->owner === null || ! $report->owner->is_active) {
            return false;
        }

        $mine = $this->scopeOf($actor);
        $theirs = $this->scopeOf($report->owner);

        return ! $mine->isEmpty() && ! $theirs->isEmpty()
            && ($mine->isAll() || $theirs->isAll() || array_intersect($mine->companyIds, $theirs->companyIds) !== []);
    }

    /** @throws AuthorizationException */
    public function authorizeOpen(HrSavedReport $report, User $actor): void
    {
        $this->canOpen($report, $actor) || throw new AuthorizationException('This report is not shared with you.');
    }

    /** @throws AuthorizationException */
    public function authorizeOwn(HrSavedReport $report, User $actor): void
    {
        $report->owner_id === $actor->id || throw new AuthorizationException('Only the person who saved this report can change it.');
    }

    /**
     * @throws LeaveDenied when the person already keeps the most reports allowed
     */
    public function save(ReportDefinition $definition, string $name, bool $shared, User $actor): HrSavedReport
    {
        if (HrSavedReport::query()->where('owner_id', $actor->id)->count() >= self::MAX_PER_OWNER) {
            throw new LeaveDenied('You keep '.self::MAX_PER_OWNER.' reports already. Delete one you no longer use first.');
        }

        $report = HrSavedReport::query()->create([
            'name' => $name,
            'dataset' => $definition->dataset->key(),
            'definition' => $definition->toArray(),
            'owner_id' => $actor->id,
            'shared' => $shared && $this->mayShare($actor),
        ]);

        $this->audit->record('hr_saved_report_created', $actor, 'hr_saved_report', $report->id, null, $report->only(['name', 'dataset', 'shared']));

        return $report;
    }

    public function update(HrSavedReport $report, ReportDefinition $definition, string $name, bool $shared, User $actor): HrSavedReport
    {
        $this->authorizeOwn($report, $actor);
        $before = $report->only(['name', 'dataset', 'definition', 'shared']);
        $report->update([
            'name' => $name,
            'dataset' => $definition->dataset->key(),
            'definition' => $definition->toArray(),
            'shared' => $shared && $this->mayShare($actor),
            'pinned' => $report->pinned && $definition->groupBy !== null,
        ]);

        $this->audit->record('hr_saved_report_changed', $actor, 'hr_saved_report', $report->id, $before, $report->only(['name', 'dataset', 'definition', 'shared']));

        return $report;
    }

    /** A copy of a report the person may open, saved as their own, private and unscheduled. */
    public function duplicate(HrSavedReport $report, User $actor): HrSavedReport
    {
        $this->authorizeOpen($report, $actor);

        if (HrSavedReport::query()->where('owner_id', $actor->id)->count() >= self::MAX_PER_OWNER) {
            throw new LeaveDenied('You keep '.self::MAX_PER_OWNER.' reports already. Delete one you no longer use first.');
        }

        $copy = HrSavedReport::query()->create([
            'name' => mb_substr('Copy of '.$report->name, 0, 120),
            'dataset' => $report->dataset,
            'definition' => $report->definition,
            'owner_id' => $actor->id,
        ]);

        $this->audit->record('hr_saved_report_created', $actor, 'hr_saved_report', $copy->id, null, $copy->only(['name', 'dataset', 'shared']) + ['copied_from' => $report->id]);

        return $copy;
    }

    public function delete(HrSavedReport $report, User $actor): void
    {
        $this->authorizeOwn($report, $actor);

        foreach ($report->files as $file) {
            Storage::disk(HrReportFile::DISK)->delete($file->path);
            $file->delete();
        }

        $this->audit->record('hr_saved_report_deleted', $actor, 'hr_saved_report', $report->id, $report->only(['name', 'dataset', 'shared']));
        $report->delete();
    }

    /** @throws LeaveDenied when the report is not grouped */
    public function pin(HrSavedReport $report, bool $pinned, User $actor): void
    {
        $this->authorizeOwn($report, $actor);

        if ($pinned && ($report->definition['group_by'] ?? null) === null) {
            throw new LeaveDenied('Only a report grouped by a column can be pinned: the dashboard shows it as a chart.');
        }

        $report->update(['pinned' => $pinned]);
        $this->audit->record($pinned ? 'hr_saved_report_pinned' : 'hr_saved_report_unpinned', $actor, 'hr_saved_report', $report->id);
    }

    /**
     * @param  array{frequency: string, day: int, format: string}|null  $schedule  Null stops the schedule.
     *
     * @throws LeaveDenied when the day does not fit the frequency
     */
    public function schedule(HrSavedReport $report, ?array $schedule, User $actor, CarbonImmutable $today): void
    {
        $this->authorizeOwn($report, $actor);
        $before = $report->only(['schedule_frequency', 'schedule_day', 'schedule_format']);

        if ($schedule === null) {
            $report->update(['schedule_frequency' => null, 'schedule_day' => null, 'schedule_format' => null, 'schedule_since' => null]);
        } else {
            $fits = $schedule['frequency'] === 'weekly' ? isset(HrSavedReport::WEEKDAYS[$schedule['day']]) : $schedule['day'] >= 1 && $schedule['day'] <= 28;

            if (! $fits || ! isset(HrSavedReport::FREQUENCIES[$schedule['frequency']]) || ! isset(TableFile::FORMATS[$schedule['format']])) {
                throw new LeaveDenied('Choose a weekday for a weekly report, or a day from 1 to 28 for a monthly one.');
            }

            $report->update([
                'schedule_frequency' => $schedule['frequency'],
                'schedule_day' => $schedule['day'],
                'schedule_format' => $schedule['format'],
                'schedule_since' => $today->toDateString(),
            ]);
        }

        $this->audit->record('hr_saved_report_scheduled', $actor, 'hr_saved_report', $report->id, $before, $report->only(['schedule_frequency', 'schedule_day', 'schedule_format']));
    }

    /** Sharing is for people who read HR records; a manager's reports about their team stay private. */
    public function mayShare(User $actor): bool
    {
        return ! $this->scopeOf($actor)->isEmpty();
    }

    private function scopeOf(User $user): Scope
    {
        return $this->scopes[$user->id] ??= $this->hrScopes->visible($user);
    }
}
