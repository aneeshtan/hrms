<?php

namespace App\Hr;

use App\Hr\Access\Scope;
use App\Hr\Approvals\Delegations;
use App\Hr\Approvals\LeaveChain;
use App\Hr\Approvals\LeaveCover;
use App\Hr\Approvals\ManagerStep;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\LeaveRules\LeaveRule;
use App\Hr\LeaveRules\LeaveTypes;
use App\Hr\Movements\ChangeRequests;
use App\Models\Department;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\EmployeeTask;
use App\Models\HrAttendanceExplanation;
use App\Models\HrExpenseClaim;
use App\Models\HrGrade;
use App\Models\HrLeaveApprovalStep;
use App\Models\HrLeaveType;
use App\Models\HrLetter;
use App\Models\HrTravelRequest;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the HR Centre page shows one person: their own leave and documents, the requests waiting for their decision,
 * who is away, and for HR the headcount and what needs attention among the people they look after, with one chosen
 * person's file. Nothing here walks the whole staff: lists are read in the database for the HR person's scope and
 * capped, and the people directory (App\Hr\People\Directory) finds anyone else.
 */
final class HrOverview
{
    /** How far ahead "Who is away" looks, in days. */
    public const AWAY_DAYS = 30;

    /** The most items of each kind gathered for "Needs HR attention". */
    public const ATTENTION_EACH = 100;

    /** The most attention items shown on the page; the directory finds the rest. */
    public const ATTENTION_SHOWN = 40;

    /** The most leave requests listed for a decision at once, oldest first; the heading counts them all. */
    public const DECIDE_SHOWN = 100;

    /** The most letter requests drafted on the page at once, oldest first. */
    public const LETTERS_SHOWN = 30;

    public function __construct(
        private readonly LeaveDesk $leave,
        private readonly HrAccess $access,
        private readonly Checklists $checklists,
        private readonly Letters $letters,
        private readonly LeaveCalendar $calendar,
        private readonly ChangeRequests $changeRequests,
        private readonly LeaveTypes $leaveTypes,
        private readonly MyOverview $mine,
        private readonly DocumentSubmissions $submissions,
        private readonly ManagerStep $managerStep,
        private readonly Delegations $delegations,
    ) {}

    /**
     * Everything HR Centre shows this person. For HR, the "People" tab carries headline figures and what needs
     * attention for the people they look after, worked out in the database; never a list of the whole staff. When HR
     * picks one person, that person's file, leave, checklists and documents are loaded too, and nobody else's.
     *
     * @param  User|null  $person  The one person HR opened on the page; the caller checks HR looks after them.
     * @return array<string, mixed>
     */
    public function for(User $viewer, ?User $person = null): array
    {
        $today = LeaveDesk::today();
        $managesHr = $this->access->manages($viewer);
        $viewer->loadMissing('employeeProfile');
        $toDecide = $this->waiting($viewer, $managesHr);

        $data = [
            'today' => $today,
            'managesHr' => $managesHr,
            'managesGroup' => $managesHr && $this->access->managesGroup($viewer),
            'balance' => $this->leave->balance($viewer, $today->year),
            'myRequests' => $viewer->leaveRequests()->with('decider:id,name', 'requester:id,name')->orderByDesc('starts_on')->limit(30)->get(),
            'behalf' => null,
            'myDocuments' => $viewer->employeeDocuments()->orderBy('expires_on')->get(),
            'mySubmissions' => $this->submissions->mine($viewer),
            'documentChecks' => collect(),
            'myProfile' => $viewer->employeeProfile,
            'toDecide' => $this->toDecide($toDecide),
            'toDecideTotal' => (clone $toDecide)->count(),
            'changesToDecide' => $this->changeRequests->waitingForManager($viewer),
            'away' => $this->away($viewer, $today),
            'person' => null,
            'attention' => [],
            'attentionTotal' => 0,
            'headcount' => null,
            // Their own steps, and those of anyone on leave they cover for.
            'myTasks' => EmployeeTask::query()->whereIn('assignee_id', [$viewer->id, ...app(LeaveCover::class)->coveredIdsFor($viewer)])->whereNull('done_at')
                ->with('user:id,name', 'assignee:id,name')->orderBy('due_on')->orderBy('sort_order')->get(),
            'myBuddy' => $viewer->employeeProfile?->buddy_id ? User::query()->whereKey($viewer->employeeProfile->buddy_id)->value('name') : null,
            'templates' => $managesHr ? $this->checklists->templates() : null,
            'myLetters' => $viewer->hrLetters()->latest('id')->limit(20)->get(),
            'lettersWaiting' => collect(),
            'lettersWaitingTotal' => 0,
            'lettersIssued' => collect(),
            'allowances' => $this->leave->allowances(),
            'policy' => $this->leave->policy(),
            'goesTo' => $this->leave->deciders($viewer)->pluck('name')->implode(', ') ?: 'HR',
            'myDelegations' => $this->delegations->of($viewer),
            'standingIn' => $this->delegations->to($viewer),
            'standingInItems' => $this->standingInItems($viewer),
            'approvesThings' => $this->approvesThings($viewer),
            'decideNotes' => [],
            'suggestions' => $this->suggestions($viewer, $managesHr),
        ];
        $data['decideNotes'] = $this->leaveNotes($data['toDecide']->pluck('id')->concat($data['myRequests']->pluck('id'))->all());
        $data['overview'] = $this->mine->for($viewer, $data['balance'], $data['away']);
        $data['leaveForm'] = $this->leaveForm($viewer, $today, $data['balance']);

        if ($managesHr) {
            $scope = $this->access->managed($viewer);
            $attention = $this->attention($scope, $today);
            $data['behalf'] = $this->behalf($scope);
            $data['attention'] = array_slice($attention, 0, self::ATTENTION_SHOWN);
            $data['attentionTotal'] = count($attention);
            $data['headcount'] = $this->headcount($scope, $today);
            $letters = $scope->constrainByUser(HrLetter::query()->where('status', HrLetter::REQUESTED));
            $data['lettersWaitingTotal'] = (clone $letters)->count();
            $data['lettersWaiting'] = $letters->with('user.employeeProfile', 'user.staffProfile', 'user.employeeDocuments')
                ->oldest('id')->limit(self::LETTERS_SHOWN)->get()
                ->each(fn (HrLetter $letter) => $letter->setAttribute('handles', $this->letters->mayHandle($viewer, $letter)))
                ->each(fn (HrLetter $letter) => $letter->setAttribute('draft', $letter->handles ? $this->letters->draft($letter) : ''));
            $data['lettersIssued'] = $scope->constrainByUser(HrLetter::query()->where('status', HrLetter::ISSUED))
                ->with('user:id,name', 'user.employeeProfile')->latest('issued_at')->limit(20)->get()
                ->each(fn (HrLetter $letter) => $letter->setAttribute('handles', $this->letters->mayHandle($viewer, $letter)));
            $data['documentChecks'] = $this->submissions->waiting($scope);
            $data['person'] = $person === null ? null : $this->personFile($person, $today);
        }

        return $data;
    }

    /**
     * What the leave form needs to help while it is filled in: each kind of leave's limits and what is left of it,
     * and the person's days off for the coming year, so the form counts the days the way the request will.
     *
     * @param  array<string, array<string, mixed>>  $balance
     * @return array{calendar: bool, accrual: bool, types: array<string, array<string, mixed>>, off: array<string, string>, today: string}
     */
    private function leaveForm(User $viewer, CarbonImmutable $today, array $balance): array
    {
        $calendarByDefault = $this->calendar->countsCalendarDays($viewer);

        return [
            'calendar' => $calendarByDefault,
            'accrual' => (bool) $this->leave->policy()['accrual'],
            'today' => $today->toDateString(),
            'off' => $this->calendar->daysOff($viewer, $today->subDays(60), $today->addDays(400)),
            'types' => collect($this->leave->typesFor($viewer))->map(fn (LeaveRule $rule): array => [
                'label' => $rule->label,
                'calendar' => $rule->counting === 'inherit' ? $calendarByDefault : $rule->counting === 'calendar',
                'maxDays' => $rule->maxDays,
                'halfDay' => $rule->halfDayAllowed,
                'attachment' => $rule->needsAttachment,
                'attachmentOver' => (float) ($rule->attachmentOverDays ?? 0),
                'left' => isset($balance[$rule->key]) ? (float) $balance[$rule->key]['left'] : null,
                'available' => isset($balance[$rule->key]) ? (float) $balance[$rule->key]['available'] : null,
            ])->all(),
        ];
    }

    /**
     * Values offered while typing in the page's free-text fields: what was typed before, then common answers. A
     * person who does not manage HR is only offered their own earlier letters' addressees, and HR those of the people
     * they look after.
     *
     * @return array{addressed_to: list<string>, purposes: list<string>, nationalities: list<string>, exit_reasons: list<string>, adjustment_notes: list<string>}
     */
    private function suggestions(User $viewer, bool $managesHr): array
    {
        $earlier = fn (Builder $query, string $column): array => $query->whereNotNull($column)->where($column, '!=', '')
            ->groupBy($column)->orderByRaw('count(*) desc')->limit(40)->pluck($column)->all();
        $merge = fn (array ...$lists): array => array_values(array_unique(array_merge(...$lists)));
        $year = LeaveDesk::today()->year;

        return [
            'addressed_to' => $merge(
                $earlier($managesHr ? $this->access->managed($viewer)->constrainByUser(HrLetter::query()) : HrLetter::query()->where('user_id', $viewer->id), 'addressed_to'),
                ['Whom it may concern', 'The Branch Manager', 'The Embassy of', 'The Consulate General of', 'The Visa Section'],
            ),
            'purposes' => ['Opening a bank account', 'Applying for a visa', 'Applying for a loan', 'Applying for a credit card', 'Renting a home', 'Sponsoring my family', 'Travel'],
            'nationalities' => $managesHr ? EmployeeProfile::NATIONALITIES : [],
            'exit_reasons' => $managesHr ? $merge($earlier($this->access->managed($viewer)->constrainByUser(EmployeeProfile::query()), 'exit_reason'), ['Better offer elsewhere', 'Relocating', 'Career change', 'Personal reasons', 'Further studies', 'End of contract', 'Performance', 'Restructuring']) : [],
            'adjustment_notes' => ['Carried forward from '.($year - 1), 'Taken before the system', 'Correction', 'Worked on a public holiday', 'Unpaid days taken off'],
        ];
    }

    /**
     * What waits for this person, for the menu badge: leave to decide, their checklist steps and everything on
     * their to-do list, and for HR the letters asked for by the people they look after.
     */
    public function waitingCount(User $viewer): int
    {
        $managesHr = $this->access->manages($viewer);

        return $this->waiting($viewer, $managesHr)->count()
            + EmployeeTask::query()->where('assignee_id', $viewer->id)->whereNull('done_at')->count()
            + $this->mine->waitingCount($viewer)
            + ($managesHr ? $this->access->managed($viewer)->constrainByUser(HrLetter::query()->where('status', HrLetter::REQUESTED)->where('user_id', '!=', $viewer->id))->count() : 0);
    }

    /**
     * Leave waiting for this person's decision: their direct reports', and those of a manager who named them their
     * delegate, and those escalated to them; for HR that of the people they look after. A request that goes through
     * several steps (App\Hr\Approvals\LeaveChain) waits for the approver of its current step instead of the line
     * manager, and not for anyone who decided an earlier step of it.
     *
     * @return Builder<LeaveRequest>
     */
    private function waiting(User $viewer, bool $managesHr): Builder
    {
        $managers = $this->managerStep->managerIdsFor($viewer);
        $escalated = $this->managerStep->escalatedIds($viewer, ManagerStep::LEAVE);
        $steps = fn ($query) => $query->select(DB::raw(1))->from('hr_leave_approval_steps')->whereColumn('hr_leave_approval_steps.leave_request_id', 'leave_requests.id');

        return LeaveRequest::query()
            ->where('status', LeaveStatus::Pending->value)
            ->where('user_id', '!=', $viewer->id)
            ->where(function (Builder $mine) use ($viewer, $managesHr, $managers, $escalated, $steps): void {
                $mine->where(fn (Builder $reports) => $reports
                    ->whereIn('user_id', User::query()->whereIn('reports_to_id', $managers)->select('id'))
                    ->whereNotExists(fn ($chained) => $steps($chained)))
                    ->orWhereExists(fn ($current) => $steps($current)->where('hr_leave_approval_steps.status', HrLeaveApprovalStep::OPEN)
                        ->whereIn('hr_leave_approval_steps.approver_id', $managers)
                        ->whereNotExists(fn ($earlier) => $earlier->select(DB::raw(1))->from('hr_leave_approval_steps as before_steps')
                            ->whereColumn('before_steps.leave_request_id', 'hr_leave_approval_steps.leave_request_id')
                            ->where('before_steps.status', HrLeaveApprovalStep::OPEN)
                            ->whereColumn('before_steps.position', '<', 'hr_leave_approval_steps.position')));

                if ($escalated !== []) {
                    $mine->orWhereIn('id', $escalated);
                }

                if ($managesHr) {
                    // Leave HR asked for on someone's behalf waits for their manager; for HR only when there is none,
                    // and never for the one who asked. App\Hr\HrAccess::canDecide() holds the same rule.
                    $mine->orWhere(fn (Builder $theirs) => $this->access->managed($viewer)->constrainByUser($theirs)
                        ->where(fn (Builder $q) => $q->whereNull('requested_by')
                            ->orWhere(fn (Builder $q) => $q->where('requested_by', '!=', $viewer->id)
                                ->whereDoesntHave('user.reportsTo', fn (Builder $manager) => $manager->where('is_active', true))))
                        ->whereNotExists(fn ($decided) => $steps($decided)->where('hr_leave_approval_steps.status', HrLeaveApprovalStep::APPROVED)
                            ->where('hr_leave_approval_steps.decided_by', $viewer->id)));
                }
            });
    }

    /**
     * What waits for this person in someone else's place, besides leave (which is in "Waiting for your decision"):
     * the attendance explanations to decide here, and how many trips and expense claims wait on Travel & expenses.
     * Null when they stand in for nobody and nothing was escalated to them.
     *
     * @return array{explanations: Collection<int, HrAttendanceExplanation>, trips: int, claims: int, notes: array<int, list<string>>}|null
     */
    private function standingInItems(User $viewer): ?array
    {
        $delegators = array_values(array_diff($this->managerStep->managerIdsFor($viewer), [$viewer->id]));
        $escalated = fn (string $subject): array => $this->managerStep->escalatedIds($viewer, $subject);

        if ($delegators === [] && $escalated(ManagerStep::EXPLANATION) === [] && $escalated(ManagerStep::TRIP) === [] && $escalated(ManagerStep::CLAIM) === []) {
            return null;
        }

        $reach = fn (Builder $items, string $subject): Builder => $items->where('user_id', '!=', $viewer->id)
            ->where(fn (Builder $mine) => $mine->whereIn('user_id', User::query()->whereIn('reports_to_id', $delegators ?: [0])->select('id'))
                ->orWhereIn('id', $escalated($subject) ?: [0]));
        $explanations = $reach(HrAttendanceExplanation::query()->where('status', HrAttendanceExplanation::PENDING), ManagerStep::EXPLANATION)
            ->with('user:id,name,reports_to_id')->orderBy('work_date')->limit(50)->get();

        return [
            'explanations' => $explanations,
            'trips' => $reach(HrTravelRequest::query()->where('status', HrTravelRequest::WAITING_MANAGER), ManagerStep::TRIP)->count(),
            'claims' => $reach(HrExpenseClaim::query()->where('status', HrExpenseClaim::WAITING_MANAGER), ManagerStep::CLAIM)->count(),
            'notes' => $this->managerStep->notes(ManagerStep::EXPLANATION, $explanations->pluck('id')),
        ];
    }

    /**
     * What to show beside leave requests: the step a request with several steps waits at, who decided in someone
     * else's place, and to whom a request was escalated.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    private function leaveNotes(array $ids): array
    {
        $notes = [];

        foreach (HrLeaveApprovalStep::query()->whereIn('leave_request_id', $ids ?: [0])->with('approver:id,name')->orderBy('position')->get()->groupBy('leave_request_id') as $requestId => $steps) {
            $current = $steps->firstWhere('status', HrLeaveApprovalStep::OPEN);

            if ($current !== null) {
                $notes[$requestId][] = app(LeaveChain::class)->describe($current, $steps->count());
            }
        }

        foreach ($this->managerStep->notes(ManagerStep::LEAVE, $ids) as $requestId => $lines) {
            $notes[$requestId] = [...($notes[$requestId] ?? []), ...$lines];
        }

        return $notes;
    }

    /** Whether the person decides for anyone as a manager, so naming a delegate makes sense: they have reports or head a department. */
    private function approvesThings(User $viewer): bool
    {
        return User::query()->where('reports_to_id', $viewer->id)->where('is_active', true)->exists()
            || Department::query()->where('head_user_id', $viewer->id)->exists();
    }

    /**
     * What HR needs to ask for leave for someone else: every kind of leave (the request refuses one not open to the
     * person), and the latest requests sent this way for the people they look after.
     *
     * @return array{types: array<string, string>, sent: Collection<int, LeaveRequest>}
     */
    private function behalf(Scope $scope): array
    {
        $types = array_map(fn (LeaveRule $rule): string => $rule->label, $this->leaveTypes->general());

        foreach ($this->leaveTypes->all() as $row) {
            if ($row->is_active && $row->status === HrLeaveType::CONFIRMED) {
                $types[$row->key] ??= $row->label;
            }
        }

        return [
            'types' => $types,
            'sent' => $scope->constrainByUser(LeaveRequest::query()->whereNotNull('requested_by'))
                ->with('user:id,name,reports_to_id', 'user.reportsTo:id,name,is_active', 'requester:id,name', 'decider:id,name')
                ->latest('id')->limit(20)->get(),
        ];
    }

    /**
     * @param  Builder<LeaveRequest>  $waiting
     * @return Collection<int, LeaveRequest>
     */
    private function toDecide(Builder $waiting): Collection
    {
        return (clone $waiting)
            ->with('user:id,name,reports_to_id', 'user.employeeProfile', 'user.staffProfile', 'requester:id,name')
            ->orderBy('starts_on')
            ->limit(self::DECIDE_SHOWN)
            ->get();
    }

    /**
     * Approved leave from today for the next AWAY_DAYS of the people this person works with: their own company (or,
     * with no company on their file, the people of their department who have none, and their reporting line), and the
     * people their HR work or viewer grant covers. Names and dates only: the kind of leave stays private.
     *
     * @return Collection<int, LeaveRequest>
     */
    private function away(User $viewer, CarbonImmutable $today): Collection
    {
        $reach = $this->access->visible($viewer);

        return LeaveRequest::query()
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('ends_on', '>=', $today->toDateString())
            ->whereDate('starts_on', '<=', $today->addDays(self::AWAY_DAYS)->toDateString())
            ->when(! $reach->isAll(), fn (Builder $leave) => $leave->where(function (Builder $near) use ($viewer, $reach): void {
                $near->whereIn('user_id', $this->colleagues($viewer));

                if (! $reach->isEmpty()) {
                    $near->orWhere(fn (Builder $covered) => $reach->constrainByUser($covered));
                }
            }))
            ->with('user:id,name')
            ->orderBy('starts_on')
            ->limit(200)
            ->get();
    }

    /**
     * The people someone sees on "Who is away": their company, or with no company their department's unplaced
     * people; and always their manager, their manager's other reports and their own reports.
     *
     * @return Builder<User>
     */
    private function colleagues(User $viewer): Builder
    {
        $companyId = $viewer->employeeProfile?->company_id;

        return User::query()->select('users.id')->where(function (Builder $people) use ($viewer, $companyId): void {
            if ($companyId !== null) {
                $people->whereIn('users.id', EmployeeProfile::query()->select('user_id')->where('company_id', $companyId));
            } else {
                $people->whereDoesntHave('employeeProfile', fn (Builder $file) => $file->whereNotNull('company_id'))
                    ->where(fn (Builder $same) => $viewer->department_id === null
                        ? $same->whereNull('users.department_id')
                        : $same->where('users.department_id', $viewer->department_id));
            }

            $people->orWhere('users.reports_to_id', $viewer->id);

            if ($viewer->reports_to_id !== null) {
                $people->orWhere('users.id', $viewer->reports_to_id)->orWhere('users.reports_to_id', $viewer->reports_to_id);
            }
        });
    }

    /**
     * One person's file, documents, checklists and this year's leave, for HR to keep on HR Centre.
     *
     * @return array{user: User, joined_on: CarbonImmutable|null, balance: array<string, mixed>, documents: Collection<int, EmployeeDocument>, buddy: string|null}
     */
    private function personFile(User $person, CarbonImmutable $today): array
    {
        $person->load([
            'employeeProfile', 'employeeDocuments', 'employeeTasks.assignee:id,name', 'staffProfile', 'department:id,name', 'reportsTo:id,name,is_active',
            'leaveRequests' => fn ($q) => $q->whereYear('starts_on', $today->year),
            'leaveAdjustments' => fn ($q) => $q->where('year', $today->year),
        ]);

        return [
            'user' => $person,
            'joined_on' => $person->employeeProfile?->joined_on ?? ($person->staffProfile?->joined_on ? CarbonImmutable::parse($person->staffProfile->joined_on) : null),
            'balance' => $this->leave->balance($person, $today->year, $person->leaveRequests, $person->leaveAdjustments),
            'documents' => $person->employeeDocuments->sortBy('expires_on')->values(),
            'buddy' => $person->employeeProfile?->buddy_id ? User::query()->whereKey($person->employeeProfile->buddy_id)->value('name') : null,
        ];
    }

    /**
     * What HR should act on for the people they look after, most urgent first. Each kind is read in one query and
     * capped, so the list stays quick however large the group.
     *
     * @return list<array{tone: string, who: string, person: int, what: string, sort: int}>
     */
    private function attention(Scope $scope, CarbonImmutable $today): array
    {
        $staff = fn (Builder $records) => $scope->constrainByUser($records->whereHas('user', fn (Builder $user) => Departments::staff($user)));
        $items = [];
        $add = function (string $tone, User $user, string $what, int $sort) use (&$items): void {
            $items[] = ['tone' => $tone, 'who' => $user->name, 'person' => $user->id, 'what' => $what, 'sort' => $sort];
        };

        $documents = $staff(EmployeeDocument::query())->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $today->addDays(max(EmployeeDocument::WARNING_DAYS))->toDateString())
            ->with('user:id,name')->orderBy('expires_on')->limit(self::ATTENTION_EACH)->get();

        foreach ($documents as $document) {
            $left = (int) $document->daysLeft($today);
            $add($left < 0 ? 'red' : ($left <= 30 ? 'amber' : 'gray'), $document->user, $document->kind->label().($left < 0 ? ' expired on ' : ' expires on ').$document->expires_on->format('j M Y'), $left);
        }

        $probations = $staff(EmployeeProfile::query())->whereNotNull('probation_ends_on')
            ->where(fn (Builder $open) => $open->whereNull('probation_outcome')->orWhere('probation_outcome', 'extended'))
            ->whereDate('probation_ends_on', '<=', $today->addDays(30)->toDateString())
            ->with('user:id,name')->orderBy('probation_ends_on')->limit(self::ATTENTION_EACH)->get();

        foreach ($probations as $profile) {
            $left = (int) $today->diffInDays($profile->probation_ends_on, false);
            $add($left < 0 ? 'red' : 'amber', $profile->user, 'Probation '.($left < 0 ? 'ended on ' : 'ends on ').$profile->probation_ends_on->format('j M Y').($profile->probation_outcome === 'extended' ? ' (extended)' : '').', no final outcome recorded', $left);
        }

        $gone = $staff(EmployeeProfile::query())->whereNotNull('left_on')->whereDate('left_on', '<', $today->toDateString())
            ->with('user:id,name')->orderBy('left_on')->limit(self::ATTENTION_EACH)->get();

        foreach ($gone as $profile) {
            $add('red', $profile->user, 'Last working day was '.$profile->left_on->format('j M Y').' and the account is still active: disable it on Team', -1000);
        }

        $checklists = $staff(EmployeeTask::query())->whereNull('done_at')
            ->selectRaw('user_id, kind, count(*) as open_steps, min(due_on) as first_due')
            ->groupBy('user_id', 'kind')->orderBy('first_due')->limit(self::ATTENTION_EACH)->toBase()->get();
        $names = User::query()->whereKey($checklists->pluck('user_id')->unique()->all())->get(['id', 'name'])->keyBy('id');

        foreach ($checklists as $open) {
            $user = $names->get((int) $open->user_id);

            if ($user === null) {
                continue;
            }

            $due = $open->first_due !== null ? CarbonImmutable::parse($open->first_due) : null;
            $late = $due !== null && $due->lessThan($today);
            $steps = (int) $open->open_steps;
            $add($late ? 'red' : 'gray', $user, ChecklistKind::from($open->kind)->label().' checklist: '.$steps.' step'.($steps === 1 ? '' : 's').' open'.($due ? ($late ? ', was due ' : ', due ').$due->format('j M Y') : ''), $late ? -500 : 500);
        }

        foreach ($this->overAllowance($scope, $today) as [$user, $over]) {
            $add('amber', $user, 'Annual leave over the allowance by '.LeaveDesk::days($over), 1000);
        }

        usort($items, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return $items;
    }

    /**
     * The people over their annual leave allowance this year. Only those whose approved annual leave, less their
     * adjustments, is above the smallest allowance anyone could have (or, when leave is earned month by month, the
     * ATTENTION_EACH who have taken the most) have their balance worked out, so this stays a few queries.
     *
     * @return list<array{User, float}>
     */
    private function overAllowance(Scope $scope, CarbonImmutable $today): array
    {
        $year = [$today->startOfYear()->toDateString(), $today->endOfYear()->toDateString()];
        $taken = $scope->constrainByUser(LeaveRequest::query())
            ->whereIn('user_id', Departments::staff(User::query())->select('id'))
            ->where('type', LeaveType::Annual->value)->where('status', LeaveStatus::Approved->value)
            ->whereBetween('starts_on', $year)
            ->groupBy('user_id')->selectRaw('user_id, sum(days) as taken')->toBase()->pluck('taken', 'user_id');

        if ($taken->isEmpty()) {
            return [];
        }

        $adjusted = LeaveAdjustment::query()->whereIn('user_id', $taken->keys()->all())->where('year', $today->year)
            ->where('type', LeaveType::Annual->value)->where('status', LeaveAdjustment::APPROVED)
            ->groupBy('user_id')->selectRaw('user_id, sum(days) as adjusted')->toBase()->pluck('adjusted', 'user_id');
        $floor = $this->leave->policy()['accrual'] ? 0.0 : $this->smallestAnnualAllowance();
        $net = $taken->map(fn ($days, $id): float => (float) $days - (float) ($adjusted[$id] ?? 0))
            ->filter(fn (float $days): bool => $days > $floor)->sortDesc()->take(self::ATTENTION_EACH);

        if ($net->isEmpty()) {
            return [];
        }

        $people = User::query()->whereKey($net->keys()->all())->with([
            'employeeProfile', 'staffProfile',
            'leaveRequests' => fn ($q) => $q->whereBetween('starts_on', $year),
            'leaveAdjustments' => fn ($q) => $q->where('year', $today->year),
        ])->get();
        $over = [];

        foreach ($people as $person) {
            $left = $this->leave->balance($person, $today->year, $person->leaveRequests, $person->leaveAdjustments)['annual']['left'];

            if ($left < 0) {
                $over[] = [$person, abs($left)];
            }
        }

        return $over;
    }

    /** The fewest annual leave days anyone can have in a full year, from every place an allowance is set. */
    private function smallestAnnualAllowance(): float
    {
        return (float) min(array_filter([
            $this->leave->allowances()['annual'],
            EmployeeProfile::query()->whereNotNull('annual_leave_days')->min('annual_leave_days'),
            HrGrade::query()->whereNotNull('annual_leave_days')->min('annual_leave_days'),
            HrLeaveType::query()->where('key', LeaveType::Annual->value)->whereNotNull('allowance_days')->min('allowance_days'),
        ], fn ($days): bool => $days !== null));
    }

    /**
     * Headcount of the people HR looks after, counted in the database.
     *
     * @return array{total: int, joined: int, left: int, departments: array<string, int>}
     */
    private function headcount(Scope $scope, CarbonImmutable $today): array
    {
        $year = [$today->startOfYear()->toDateString(), $today->endOfYear()->toDateString()];
        $staff = $scope->constrainUsers(Departments::staff(User::query()));
        $byDepartment = (clone $staff)->toBase()->selectRaw('department_id, count(*) as people')->groupBy('department_id')->pluck('people', 'department_id');
        $names = Department::query()->whereKey($byDepartment->keys()->filter()->all())->pluck('name', 'id');
        $departments = [];

        foreach ($byDepartment as $id => $count) {
            $name = $names[$id] ?? 'No department';
            $departments[$name] = ($departments[$name] ?? 0) + (int) $count;
        }

        ksort($departments);

        return [
            'total' => (int) $byDepartment->sum(),
            'joined' => (clone $staff)->where(fn (Builder $joined) => $joined
                ->whereHas('employeeProfile', fn (Builder $file) => $file->whereBetween('joined_on', $year))
                ->orWhere(fn (Builder $sales) => $sales->whereDoesntHave('employeeProfile', fn (Builder $file) => $file->whereNotNull('joined_on'))
                    ->whereHas('staffProfile', fn (Builder $profile) => $profile->whereBetween('joined_on', $year))))->count(),
            'left' => $scope->constrainByUser(EmployeeProfile::query())->whereBetween('left_on', $year)->count(),
            'departments' => $departments,
        ];
    }
}
