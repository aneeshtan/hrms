<?php

namespace App\Hr;

use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\AttendanceSummary;
use App\Hr\Attendance\DayStatus;
use App\Hr\Attendance\DoorStart;
use App\Hr\Engage\Recognition;
use App\Hr\Engage\Surveys;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\Performance\Cycles;
use App\Hr\Policies\PolicyLibrary;
use App\Models\EmployeeDocument;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\HrAttendanceExplanation;
use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\HrExpenseClaim;
use App\Models\HrRequest;
use App\Models\HrThanks;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The Overview of HR Centre, the same for everyone on staff: what waits for the person, their own figures, and what is
 * good to know. It only gathers what each page of the People area already holds about them.
 */
final class MyOverview
{
    /** How far ahead the next public holiday is looked for, in days. */
    private const HOLIDAY_DAYS = 200;

    public function __construct(
        private readonly AttendanceBook $book,
        private readonly LeaveCalendar $calendar,
        private readonly PolicyLibrary $policies,
        private readonly Surveys $surveys,
        private readonly Recognition $recognition,
        private readonly DoorStart $door,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $balance  The person's leave balance this year.
     * @param  Collection<int, LeaveRequest>  $away  Approved leave, from today, of the people the person works with (HrOverview::away).
     * @return array{todo: list<array{tone: string, title: string, detail: string, action: string, url: string}>, figures: list<array{label: string, value: string, unit: string, notes: list<array{text: string, tone: string}>, link: string, url: string}>, news: array<string, mixed>}
     */
    public function for(User $person, array $balance, Collection $away): array
    {
        [$today, $month, $days, $courses, $claims, $requests, $cycle, $appraisal] = $this->facts($person);

        return [
            'todo' => $this->todo($person, $today, $days, $courses, $claims, $requests, $cycle, $appraisal),
            'figures' => $this->figures($person, $today, array_filter($days, fn (string $key): bool => $key >= $month->toDateString(), ARRAY_FILTER_USE_KEY), $balance, $courses, $claims, $requests, $cycle, $appraisal),
            'news' => $this->news($person, $today, $away),
        ];
    }

    /** How many things wait for the person: the length of their to-do list. */
    public function waitingCount(User $person): int
    {
        [$today, , $days, $courses, $claims, $requests, $cycle, $appraisal] = $this->facts($person);

        return count($this->todo($person, $today, $days, $courses, $claims, $requests, $cycle, $appraisal));
    }

    /** @return array{CarbonImmutable, CarbonImmutable, array<string, DayStatus>, Collection<int, HrCourseEnrolment>, Collection<int, HrExpenseClaim>, Collection<int, HrRequest>, HrAppraisalCycle|null, HrAppraisal|null} */
    private function facts(User $person): array
    {
        $person->loadMissing('employeeProfile.grade');
        $today = LeaveDesk::today();
        $month = $today->startOfMonth();
        // From last month, so a day missed near its end is still asked about after the month turns.
        $days = $this->book->grid(collect([$person]), $month->subMonth(), $today)[$person->id];
        $courses = HrCourseEnrolment::query()->where('user_id', $person->id)
            ->whereHas('course', fn ($courses) => $courses->where('status', HrCourse::PUBLISHED))
            ->with('course:id,title')->orderByDesc('id')->get()->unique('hr_course_id')->values();
        $claims = HrExpenseClaim::query()->where('user_id', $person->id)
            ->whereIn('status', [HrExpenseClaim::DRAFT, HrExpenseClaim::WAITING_MANAGER, HrExpenseClaim::WAITING_HR])->latest('id')->get();
        $requests = HrRequest::query()->where('user_id', $person->id)->whereIn('status', HrRequest::ACTIVE)->latest('id')->get();
        $cycle = app(Cycles::class)->currentFor($person);
        $appraisal = $cycle?->appraisals()->where('user_id', $person->id)->withCount('goals')->first();

        return [$today, $month, $days, $courses, $claims, $requests, $cycle, $appraisal];
    }

    /**
     * What waits for the person, most urgent first.
     *
     * @param  array<string, DayStatus>  $days
     * @param  Collection<int, HrCourseEnrolment>  $courses
     * @param  Collection<int, HrExpenseClaim>  $claims
     * @param  Collection<int, HrRequest>  $requests
     * @return list<array{tone: string, title: string, detail: string, action: string, url: string}>
     */
    private function todo(User $person, CarbonImmutable $today, array $days, Collection $courses, Collection $claims, Collection $requests, ?HrAppraisalCycle $cycle, ?HrAppraisal $appraisal): array
    {
        $items = [];
        $add = function (string $tone, string $title, string $detail, string $action, string $url) use (&$items): void {
            $items[] = compact('tone', 'title', 'detail', 'action', 'url');
        };
        $due = fn (?CarbonImmutable $date): string => $date === null ? 'No due date' : ($date->lt($today) ? 'Was due ' : 'Due ').$date->format('j M Y');
        $tone = fn (?CarbonImmutable $date): string => $date === null ? 'gray' : ($date->lt($today) ? 'red' : ($today->diffInDays($date) <= 7 ? 'amber' : 'gray'));

        $policies = $this->policies->waitingFor(collect([$person]))[$person->id] ?? [];
        if ($policies !== []) {
            $titles = array_map(fn (array $row): string => $row['policy']->title, array_values($policies));
            $add('amber', count($titles) === 1 ? 'Read and sign a policy' : 'Read and sign '.count($titles).' policies', $this->some($titles), 'Read and sign', route('hr.policies.index').'#waiting');
        }

        foreach ($courses->reject(fn (HrCourseEnrolment $course): bool => $course->isDone()) as $course) {
            $add($tone($course->due_on), ($course->started_at === null ? 'Start' : 'Finish').' the course '.$course->course->title, ($course->source === 'day_one' ? 'Part of your first week. ' : '').$due($course->due_on), $course->started_at === null ? 'Start' : 'Continue', route('hr.learning.courses.show', $course->hr_course_id));
        }

        foreach ($this->surveys->waitingFor($person, $today) as $invitation) {
            $add($tone($invitation->closes_on), 'Answer the survey '.$invitation->survey->title, $invitation->closes_on === null ? 'Open now' : 'Closes '.$invitation->closes_on->format('j M Y'), 'Answer', route('hr.surveys.index').'#waiting');
        }

        $unexplained = array_filter($days, fn (DayStatus $day): bool => $day->date < $today->toDateString()
            && in_array($day->status, [DayStatus::ABSENT, DayStatus::MISSING_OUT], true)
            && ($day->explanation === null || $day->explanation->status === HrAttendanceExplanation::REJECTED));
        if ($unexplained !== []) {
            $dates = array_map(fn (DayStatus $day): string => CarbonImmutable::parse($day->date)->format('j M'), array_values($unexplained));
            $absent = array_filter($unexplained, fn (DayStatus $day): bool => $day->status === DayStatus::ABSENT) !== [];
            $latest = CarbonImmutable::parse(array_key_last($unexplained));
            $add($absent ? 'red' : 'amber', 'Explain '.(count($dates) === 1 ? 'a day' : count($dates).' days').' of attendance', 'Absent or no punch-out: '.$this->some($dates, 4), 'Explain', route('hr.attendance.index', ['month' => $latest->format('Y-m')]).'#my-month');
        }

        if ($appraisal !== null && $cycle->status === HrAppraisalCycle::GOAL_SETTING && in_array($appraisal->goals_status, [HrAppraisal::GOALS_DRAFT, HrAppraisal::GOALS_RETURNED], true)) {
            $add($tone($cycle->goal_setting_to), $appraisal->goals_status === HrAppraisal::GOALS_RETURNED ? 'Change your goals and send them again' : 'Set your goals for '.$cycle->year, $due($cycle->goal_setting_to), 'Open goals', route('hr.performance.show', $appraisal).'#goals');
        }
        if ($appraisal !== null && $cycle->status === HrAppraisalCycle::APPRAISAL && $appraisal->self_submitted_at === null) {
            $add($tone($cycle->self_due_on), 'Write your self-appraisal for '.$cycle->year, $due($cycle->self_due_on), 'Open', route('hr.performance.show', $appraisal).'#ratings');
        }

        foreach ($requests->where('status', HrRequest::WAITING) as $request) {
            $add('amber', 'Reply about '.$request->subject, 'HR or IT is waiting for your answer', 'Reply', route('hr.requests.show', $request));
        }

        foreach ($claims->where('status', HrExpenseClaim::DRAFT) as $claim) {
            $add('gray', 'Finish your expense claim '.$claim->title, 'Saved, not sent yet', 'Open', route('hr.travel.claims.show', $claim));
        }

        foreach (HrTravelRequest::query()->where('user_id', $person->id)->where('status', HrTravelRequest::COMPLETED)->whereDate('ends_on', '>=', $today->subDays(30)->toDateString())->whereDoesntHave('claims')->get() as $trip) {
            $add('gray', 'Claim what you spent in '.$trip->city, 'Trip ended '.$trip->ends_on->format('j M Y'), 'Claim', route('hr.travel.index').'#trip-claims');
        }

        foreach ($person->employeeDocuments()->orderBy('expires_on')->get() as $document) {
            /** @var EmployeeDocument $document */
            if ($document->stage($today) !== null) {
                $left = (int) $document->daysLeft($today);
                $add($left < 0 ? 'red' : ($left <= 30 ? 'amber' : 'gray'), 'Renew your '.Str::lcfirst($document->kind->label()), ($left < 0 ? 'Expired ' : 'Expires ').$document->expires_on->format('j M Y').'. Send HR the new copy', 'Send the new copy', route('hr.index').'#send-document');
            }
        }

        $order = ['red' => 0, 'amber' => 1, 'gray' => 2];

        return collect($items)->sortBy(fn (array $item): int => $order[$item['tone']])->values()->all();
    }

    /**
     * @param  array<string, DayStatus>  $days  This month up to today.
     * @param  array<string, array<string, mixed>>  $balance
     * @param  Collection<int, HrCourseEnrolment>  $courses
     * @param  Collection<int, HrExpenseClaim>  $claims
     * @param  Collection<int, HrRequest>  $requests
     * @return list<array{label: string, value: string, unit: string, notes: list<array{text: string, tone: string}>, link: string, url: string}>
     */
    private function figures(User $person, CarbonImmutable $today, array $days, array $balance, Collection $courses, Collection $claims, Collection $requests, ?HrAppraisalCycle $cycle, ?HrAppraisal $appraisal): array
    {
        $number = fn (float $value): string => rtrim(rtrim(number_format($value, 1), '0'), '.');
        $note = fn (string $text, string $tone = ''): array => ['text' => $text, 'tone' => $tone];
        $figures = [];

        if (isset($balance['annual'])) {
            $annual = $balance['annual'];
            $figures[] = [
                'label' => 'Annual leave', 'value' => $number($annual['left']), 'unit' => 'of '.$number($annual['allowance']).' days left',
                'notes' => array_values(array_filter([
                    $annual['waiting'] > 0 ? $note(LeaveDesk::days($annual['waiting']).' waiting for approval', 'amber') : null,
                    isset($balance['sick']) ? $note('Sick leave: '.LeaveDesk::days($balance['sick']['left']).' left') : null,
                ])),
                'link' => 'My leave', 'url' => '#me',
            ];
        }

        $linked = filled($person->employeeProfile?->scanner_user_id);
        $counted = array_filter($days, fn (string $key): bool => $this->door->counts($key), ARRAY_FILTER_USE_KEY);
        $from = $this->door->from();
        $started = $from !== null && $this->door->counts($today);
        $linked = $linked && $started;
        $totals = AttendanceSummary::totals($counted, false);
        $figures[] = [
            'label' => 'Attendance in '.$today->format('F'),
            'value' => $linked ? $number($totals['present_days']) : '—',
            'unit' => $linked ? 'of '.$totals['working_days'].' working days so far' : '',
            'notes' => $linked ? array_values(array_filter([
                $totals['late_days'] > 0 ? $note('Late '.$totals['late_days'].($totals['late_days'] === 1 ? ' time' : ' times'), 'amber') : $note('Never late', 'green'),
                $totals['unexplained_absence_days'] > 0 ? $note($number($totals['unexplained_absence_days']).' absent, not explained', 'red') : null,
            ])) : [$note(match (true) {
                $started => 'HR has not linked your door scanner ID yet',
                $from !== null && $from->gt($today) => 'Door attendance starts on '.$from->format('j F'),
                default => 'Door attendance has not started yet',
            })],
            'link' => 'My attendance', 'url' => route('hr.attendance.index').'#my-month',
        ];

        $done = $courses->filter(fn (HrCourseEnrolment $course): bool => $course->isDone())->count();
        $overdue = $courses->filter(fn (HrCourseEnrolment $course): bool => $course->isOverdue($today))->count();
        $figures[] = [
            'label' => 'Courses', 'value' => $courses->isEmpty() ? '0' : (string) $done, 'unit' => $courses->isEmpty() ? 'given to you' : 'of '.$courses->count().' finished',
            'notes' => $overdue > 0 ? [$note($overdue.' overdue', 'red')] : [],
            'link' => 'My learning', 'url' => route('hr.learning.index'),
        ];

        $figures[] = [
            'label' => $cycle === null ? 'Goals' : 'Goals for '.$cycle->year,
            'value' => $appraisal === null ? '—' : (string) $appraisal->goals_count,
            'unit' => $appraisal === null ? '' : ($appraisal->goals_count === 1 ? 'goal' : 'goals'),
            'notes' => [$appraisal === null ? $note('No review is open for you now') : $note(match ($appraisal->goals_status) {
                HrAppraisal::GOALS_APPROVED => 'Approved',
                HrAppraisal::GOALS_SUBMITTED => 'With your manager',
                HrAppraisal::GOALS_RETURNED => 'Sent back for changes',
                default => 'Not sent yet',
            }, $appraisal->goals_status === HrAppraisal::GOALS_APPROVED ? 'green' : 'amber')],
            'link' => 'My performance', 'url' => $appraisal === null ? route('hr.performance.index') : route('hr.performance.show', $appraisal),
        ];

        $sent = $claims->where('status', '!=', HrExpenseClaim::DRAFT);
        $figures[] = [
            'label' => 'Expense claims', 'value' => (string) $sent->count(), 'unit' => 'being checked',
            'notes' => $sent->isEmpty() ? [] : [$note($sent->first()->title.': '.Str::lcfirst($sent->first()->statusLabel()))],
            'link' => 'My expenses', 'url' => route('hr.travel.index').'#in-progress',
        ];

        $figures[] = [
            'label' => 'Requests to HR and IT', 'value' => (string) $requests->count(), 'unit' => 'open',
            'notes' => $requests->isEmpty() ? [] : [$note($requests->first()->subject.': '.Str::lcfirst($requests->first()->status === HrRequest::WAITING ? 'Waiting for you' : $requests->first()->statusLabel()))],
            'link' => 'My requests', 'url' => route('hr.requests.index').'#mine',
        ];

        return $figures;
    }

    /**
     * @param  Collection<int, LeaveRequest>  $away
     * @return array{needsEmergencyContact: bool, leave: LeaveRequest|null, holiday: array{date: CarbonImmutable, name: string, days: int}|null, awayToday: list<string>, announcements: Collection<int, mixed>, thanks: Collection<int, HrThanks>}
     */
    private function news(User $person, CarbonImmutable $today, Collection $away): array
    {
        $holidays = array_filter($this->calendar->daysOff($person, $today, $today->addDays(self::HOLIDAY_DAYS)));
        $next = array_key_first($holidays);
        $date = $next === null ? null : CarbonImmutable::parse($next, $today->timezone);

        return [
            'needsEmergencyContact' => blank($person->employeeProfile?->emergency_contact),
            'leave' => $away->where('user_id', $person->id)->first(),
            'holiday' => $date === null ? null : ['date' => $date, 'name' => $holidays[$next], 'days' => (int) $today->diffInDays($date)],
            'awayToday' => $away->filter(fn (LeaveRequest $leave): bool => $leave->user_id !== $person->id && $leave->starts_on->lessThanOrEqualTo($today))
                ->map(fn (LeaveRequest $leave): string => $leave->user->name)->unique()->values()->all(),
            'announcements' => $this->recognition->announcements($today)->take(3),
            'thanks' => HrThanks::query()->where('to_user_id', $person->id)->whereNull('hidden_at')
                ->where('created_at', '>=', now()->subDays(30))->with('from:id,name')->latest('id')->limit(2)->get(),
        ];
    }

    /** @param  list<string>  $names */
    private function some(array $names, int $limit = 3): string
    {
        $more = count($names) - $limit;

        return implode(', ', array_slice($names, 0, $limit)).($more > 0 ? ' and '.$more.' more' : '');
    }
}
