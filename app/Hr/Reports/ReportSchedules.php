<?php

namespace App\Hr\Reports;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrAccessGrant;
use App\Models\HrReportSchedule;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * HR reports sent on a schedule. Once a week (from Monday) or once a month (from the 1st) each person a schedule names
 * gets a notice in their bell with a link that opens the report for the period just ended. Nothing is emailed.
 *
 * A schedule belongs to the HR person who made it: they and group HR see and remove it. Each person it names gets the
 * figures for the people THEY may read, never the maker's: the link opens the Reports page, which counts for whoever
 * opens it, and a recipient who reads only part of the group finds their own headline figure in the notice. Only
 * people who do HR work or read HR figures through a grant (a country manager) can be named, and someone who no
 * longer does is not told.
 */
final class ReportSchedules
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
        private readonly Workforce $workforce,
    ) {}

    /**
     * @return Collection<int, HrReportSchedule>
     */
    public function all(): Collection
    {
        return HrReportSchedule::query()->orderBy('report_key')->orderBy('id')->get();
    }

    /**
     * The schedules a person sees on the Reports page: every one for group HR, otherwise those they made.
     *
     * @return Collection<int, HrReportSchedule>
     */
    public function visibleTo(User $actor): Collection
    {
        return HrReportSchedule::query()
            ->when(! $this->access->managesGroup($actor), fn ($schedules) => $schedules->where('created_by', $actor->id))
            ->orderBy('report_key')
            ->orderBy('id')
            ->get();
    }

    /**
     * The people a schedule may name: active staff who do HR work for anyone, administrators included, and those who
     * read HR figures through a viewer grant.
     *
     * @return Collection<int, User>
     */
    public function possibleRecipients(): Collection
    {
        $viewerIds = HrAccessGrant::query()->where('capability', HrAccessGrant::VIEWER)->distinct()->pluck('user_id');
        $viewers = $viewerIds->isEmpty()
            ? collect()
            : User::query()->whereIn('id', $viewerIds)->where('is_active', true)->with('employeeProfile')->get()
                ->filter(fn (User $user): bool => $this->scopes->isViewer($user));

        return $this->access->hrPeople(withAdministrators: true)->concat($viewers)->unique('id')->sortBy('name')->values();
    }

    /**
     * @param  array{report_key: string, frequency: string, recipient_ids: list<int|string>}  $input
     *
     * @throws LeaveDenied when nobody who may see the report is chosen
     */
    public function add(array $input, User $actor): HrReportSchedule
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $allowed = $this->possibleRecipients()->pluck('id')->all();
        $recipients = array_values(array_unique(array_intersect(array_map(intval(...), $input['recipient_ids']), $allowed)));

        if ($recipients === []) {
            throw new LeaveDenied('Choose at least one person who looks after HR to send the report to.');
        }

        $schedule = HrReportSchedule::query()->create([
            'report_key' => $input['report_key'],
            'frequency' => $input['frequency'],
            'recipient_ids' => $recipients,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_report_schedule_added', $actor, 'hr_report_schedule', $schedule->id, null, $schedule->only(['report_key', 'frequency', 'recipient_ids']));

        return $schedule;
    }

    /** @throws AuthorizationException when the schedule is someone else's and the person is not group HR */
    public function remove(HrReportSchedule $schedule, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($schedule->created_by !== $actor->id && ! $this->access->managesGroup($actor)) {
            throw new AuthorizationException('Only the person who scheduled this report, or HR for the whole group, can remove it.');
        }

        $this->audit->record('hr_report_schedule_removed', $actor, 'hr_report_schedule', $schedule->id, $schedule->only(['report_key', 'frequency', 'recipient_ids']));
        $schedule->delete();
    }

    /**
     * Sends every schedule that has not gone out yet in the current week or month.
     *
     * @return int How many notices were dropped in bells.
     */
    public function sendDue(CarbonImmutable $today): int
    {
        $allowed = $this->possibleRecipients()->keyBy('id');
        $sent = 0;

        foreach ($this->all() as $schedule) {
            $periodStart = $this->periodStart($schedule->frequency, $today);

            if ($schedule->last_sent_on !== null && $schedule->last_sent_on->gte($periodStart)) {
                continue;
            }

            foreach ($schedule->recipient_ids as $recipientId) {
                $recipient = $allowed->get((int) $recipientId);

                if ($recipient !== null) {
                    $recipient->notify($this->notice($schedule, $today, $periodStart, $recipient));
                    $sent++;
                }
            }

            $schedule->update(['last_sent_on' => $today->toDateString()]);
        }

        return $sent;
    }

    /** The first day of the week (Monday) or month the given day is in. */
    public function periodStart(string $frequency, CarbonImmutable $today): CarbonImmutable
    {
        return $frequency === 'weekly' ? $today->startOfWeek(CarbonImmutable::MONDAY)->startOfDay() : $today->startOfMonth();
    }

    /**
     * The headline figure of a report for one recipient, counted over the people they may read.
     *
     * @return array{label: string, value: int}
     */
    public function headline(HrReportSchedule $schedule, User $recipient, CarbonImmutable $today, CarbonImmutable $periodStart): array
    {
        $figures = $this->workforce->forActor($recipient);
        $periodEnd = $periodStart->subDay();

        return match ($schedule->report_key) {
            'expiring_documents' => ['label' => 'documents expiring', 'value' => array_sum(array_column($figures->expiringDocuments($today), 'count'))],
            'joiners_leavers' => ['label' => 'joiners', 'value' => $figures->joinerCount($this->periodStart($schedule->frequency, $periodEnd), $periodEnd)],
            default => ['label' => 'headcount', 'value' => $figures->headcount($periodEnd)],
        };
    }

    /**
     * The notice for a schedule and one recipient. Headcount and movement are read as at the last day of the period
     * just ended; documents about to expire are read from today. A recipient who reads only part of the group is told
     * their own figure, so a country's HR never receives the group's.
     */
    private function notice(HrReportSchedule $schedule, CarbonImmutable $today, CarbonImmutable $periodStart, User $recipient): HrNotice
    {
        $periodEnd = $periodStart->subDay();
        $asAt = $schedule->report_key === 'expiring_documents' ? $today : $periodEnd;
        $anchor = HrReportSchedule::REPORTS[$schedule->report_key]['anchor'] ?? 'headcount';

        $body = match (true) {
            $schedule->report_key === 'expiring_documents' => 'Staff documents that expire in the next '.Workforce::DOCUMENT_DAYS.' days, by kind.',
            $schedule->frequency === 'weekly' => 'For the week to '.$periodEnd->format('j M Y').'.',
            default => 'For '.$periodEnd->format('F Y').'.',
        };

        if (! $this->scopes->visible($recipient)->isAll()) {
            $headline = $this->headline($schedule, $recipient, $today, $periodStart);
            $body .= ' For the people you look after: '.$headline['label'].' '.$headline['value'].'.';
        }

        return new HrNotice(
            HrNotice::REPORT_READY,
            $schedule->label().' report is ready',
            $body,
            route('hr.reports.index', ['as_at' => $asAt->toDateString()]).'#'.$anchor,
        );
    }
}
