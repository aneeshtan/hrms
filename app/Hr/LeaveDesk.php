<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Documents\MalwareScanner;
use App\Hr\Approvals\LeaveChain;
use App\Hr\Approvals\LeaveCover;
use App\Hr\Approvals\ManagerStep;
use App\Hr\LeaveRules\CompOff;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\LeaveRules\LeaveRule;
use App\Hr\LeaveRules\LeaveTypes;
use App\Hr\Org\Organisation;
use App\Models\HrCompany;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Leave requests, their decisions and each person's balance.
 *
 * Leave is counted in working days: Monday to Friday less the holidays on the office calendar (the one KPIs use), so
 * a week off over a public holiday uses four days. Annual and sick leave have a yearly allowance, kept in the
 * settings table under `hr_leave`; a person's employee file may give them a different annual figure, and failing that
 * their grade may. A request counts in the year it starts. HR may switch on monthly accrual, carry unused annual leave
 * into the next year up to a limit, and add or take off days for a person by hand.
 *
 * Someone placed in a company follows that company's country instead: its working week, working or calendar days and
 * confirmed public holidays (App\Hr\LeaveRules\LeaveCalendar), and the kinds of leave HR entered for it with their
 * limits (App\Hr\LeaveRules\LeaveTypes). With nothing entered, everything above holds unchanged.
 *
 * A request is decided by the person's manager or HR (HrAccess::canDecide); while the manager is away, by their
 * delegate too, and after an escalation by its target (App\Hr\Approvals\ManagerStep). Where HR set more than one
 * approval step for the person's company, the request goes through them in turn (App\Hr\Approvals\LeaveChain).
 */
final class LeaveDesk
{
    public const SETTING = 'hr_leave';

    /** Working days a year when HR has set nothing: 25 annual and 15 sick. */
    public const DEFAULT_ALLOWANCES = ['annual' => 25.0, 'sick' => 15.0];

    /** @var array{annual: float, sick: float}|null Read once per instance. */
    private ?array $allowances = null;

    /** @var array{accrual: bool, carry_max: float}|null Read once per instance. */
    private ?array $policy = null;

    public function __construct(
        private readonly WorkingCalendar $calendar,
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly Organisation $organisation,
        private readonly LeaveTypes $types,
        private readonly LeaveCalendar $leaveCalendar,
        private readonly CompOff $compOff,
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
        private readonly LeaveChain $chain,
        private readonly ManagerStep $managerStep,
        private readonly OwnRecord $ownRecord,
    ) {}

    /** Today's date in the office, as a plain date (midnight UTC) so it compares day for day with stored dates. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(WorkingCalendar::TIMEZONE)->toDateString(), 'UTC');
    }

    /**
     * The time zone a person works in: their company's, else the company's parent's, else the office time zone. Someone
     * with no company, or no person at all, follows the office.
     */
    public function timezoneFor(?User $person): string
    {
        $company = $person === null ? null : $this->organisation->companyOf($person);
        $zone = $company?->timezone ?: ($company?->parent_id === null ? null : $this->organisation->companies()->get($company->parent_id)?->timezone);

        return self::validZone($zone) ? (string) $zone : WorkingCalendar::TIMEZONE;
    }

    /** Drops the kinds of leave, holidays and companies this instance remembers, so the next lookup reads them again. */
    public function forget(): void
    {
        $this->types->forget();
        $this->leaveCalendar->forget();
        $this->organisation->forget();
    }

    /** Today's date where the person works, as a plain date (midnight UTC), like today(). */
    public function todayFor(?User $person): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->timezoneFor($person))->toDateString(), 'UTC');
    }

    private static function validZone(?string $zone): bool
    {
        if ($zone === null || $zone === '') {
            return false;
        }

        try {
            new \DateTimeZone($zone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{annual: float, sick: float} */
    public function allowances(): array
    {
        return $this->allowances ??= $this->readAllowances();
    }

    /** @return array{annual: float, sick: float} */
    private function readAllowances(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);

        return [
            'annual' => (float) ($saved['annual'] ?? self::DEFAULT_ALLOWANCES['annual']),
            'sick' => (float) ($saved['sick'] ?? self::DEFAULT_ALLOWANCES['sick']),
        ];
    }

    /**
     * How annual leave builds up: whether it is earned month by month, and the most unused days carried into the
     * next year.
     *
     * @return array{accrual: bool, carry_max: float}
     */
    public function policy(): array
    {
        if ($this->policy === null) {
            $saved = (array) $this->settings->get(self::SETTING, []);
            $this->policy = ['accrual' => (bool) ($saved['accrual'] ?? false), 'carry_max' => (float) ($saved['carry_max'] ?? 0)];
        }

        return $this->policy;
    }

    /**
     * The two switches of the Leave rules page: whether a request beyond the balance is refused when it is made, and
     * whether carried-forward leave waits for HR's approval. Both are off unless HR turns them on.
     *
     * @return array{refuse_beyond_balance: bool, carry_needs_approval: bool}
     */
    public function rules(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);

        return [
            'refuse_beyond_balance' => (bool) ($saved['refuse_beyond_balance'] ?? false),
            'carry_needs_approval' => (bool) ($saved['carry_needs_approval'] ?? false),
        ];
    }

    /** The general allowances and carry-forward policy apply to everyone, so only HR for the whole group changes them. */
    public function saveAllowances(float $annual, float $sick, User $actor, ?bool $accrual = null, ?float $carryMax = null): void
    {
        $this->access->authorizeGroup($actor);
        $policy = $this->policy() + $this->rules();

        $this->settings->set(self::SETTING, [
            'annual' => $annual,
            'sick' => $sick,
            'accrual' => $accrual ?? $policy['accrual'],
            'carry_max' => $carryMax ?? $policy['carry_max'],
            'refuse_beyond_balance' => $policy['refuse_beyond_balance'],
            'carry_needs_approval' => $policy['carry_needs_approval'],
        ], $actor);
        $this->allowances = null;
        $this->policy = null;
    }

    /** Saves the two switches of the Leave rules page, leaving the allowances as they are. HR for the whole group only. */
    public function saveRules(bool $refuseBeyondBalance, bool $carryNeedsApproval, User $actor): void
    {
        $this->access->authorizeGroup($actor);
        $before = $this->policy() + $this->rules();
        $allowances = $this->allowances();

        $this->settings->set(self::SETTING, [
            'annual' => $allowances['annual'],
            'sick' => $allowances['sick'],
            'accrual' => $before['accrual'],
            'carry_max' => $before['carry_max'],
            'refuse_beyond_balance' => $refuseBeyondBalance,
            'carry_needs_approval' => $carryNeedsApproval,
        ], $actor);
        $this->allowances = null;
        $this->policy = null;

        $this->audit->record('leave_rules_saved', $actor, 'setting', self::SETTING,
            ['refuse_beyond_balance' => $before['refuse_beyond_balance'], 'carry_needs_approval' => $before['carry_needs_approval']],
            ['refuse_beyond_balance' => $refuseBeyondBalance, 'carry_needs_approval' => $carryNeedsApproval]);
    }

    /** The working days of the office calendar from $start to $end, both included; half of one for a half day. */
    public function workingDays(CarbonImmutable $start, CarbonImmutable $end, bool $halfDay = false): float
    {
        $count = 0;

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            if ($this->calendar->isWorkingDay(CarbonImmutable::parse($day->toDateString().' 12:00', WorkingCalendar::TIMEZONE))) {
                $count++;
            }
        }

        return $halfDay && $count === 1 ? 0.5 : (float) $count;
    }

    /**
     * The days a request uses for this person: by their company's working week, counting and confirmed holidays, or
     * by the office calendar when they have no company.
     *
     * @param  string  $counting  "working", "calendar", or "inherit" to follow the company.
     */
    public function daysFor(User $person, CarbonImmutable $start, CarbonImmutable $end, bool $halfDay = false, string $counting = 'inherit'): float
    {
        return $this->leaveCalendar->days($person, $start, $end, $halfDay, $counting);
    }

    /**
     * The kinds of leave this person may ask for, by key.
     *
     * @return array<string, LeaveRule>
     */
    public function typesFor(User $person): array
    {
        $this->types->forget();
        $types = $this->types->for($person);

        if (! app(HrSections::class)->isOn('comp_off')) {
            unset($types[LeaveType::CompOff->value]);
        }

        return $types;
    }

    /**
     * Records a request and tells whoever decides it. The request is refused, with the reason, when the kind of leave
     * is not open to the person or one of its limits is not met.
     *
     * @param  array{type: string, starts_on: string, ends_on: string, half_day?: bool, reason?: string|null, replacement_id?: int|string|null}  $input
     * @param  UploadedFile|null  $attachment  A supporting document (PDF, JPG or PNG), kept in the private document store.
     * @param  User|null  $onBehalfBy  Who in HR asks, when the person cannot. The supporting document may then follow later.
     */
    public function request(User $person, array $input, ?UploadedFile $attachment = null, ?User $onBehalfBy = null): LeaveRequest
    {
        $own = $onBehalfBy === null;

        if ($person->employeeProfile?->isConsultant()) {
            throw new LeaveDenied('Leave does not apply to consultants. '.($own ? 'Agree time away with the person you report to.' : 'Their manager agrees time away with them.'));
        }

        $deciders = $own ? $this->deciders($person) : $this->behalfDeciders($person, $onBehalfBy);
        $replacement = app(LeaveCover::class)->check($person, ($input['replacement_id'] ?? null) ? (int) $input['replacement_id'] : null);

        $this->types->forget();
        $this->leaveCalendar->forget();
        $this->organisation->forget();
        $rule = $this->types->find($person, (string) $input['type']);

        if ($rule === null || ($rule->isCompOff() && ! app(HrSections::class)->isOn('comp_off'))) {
            throw new LeaveDenied('That kind of leave is not open to '.($own ? 'you' : $person->name).'. Choose one from the list.');
        }

        $start = CarbonImmutable::parse($input['starts_on'])->startOfDay();
        $end = CarbonImmutable::parse($input['ends_on'])->startOfDay();
        $halfDay = (bool) ($input['half_day'] ?? false);

        if ($halfDay && ! $start->equalTo($end)) {
            throw new LeaveDenied('A half day is for a single date. Choose the same first and last day.');
        }

        if ($halfDay && ! $rule->halfDayAllowed) {
            throw new LeaveDenied($rule->label.' cannot be taken as a half day.');
        }

        $days = $this->daysFor($person, $start, $end, $halfDay, $rule->counting);

        if ($days <= 0) {
            throw new LeaveDenied('Those dates have no working days: they fall on a weekend or a public holiday.');
        }

        $this->assertEligible($person, $rule, $start, $days, $own);

        $clash = $person->leaveRequests()
            ->whereIn('status', [LeaveStatus::Pending->value, LeaveStatus::Approved->value])
            ->whereDate('starts_on', '<=', $end->toDateString())
            ->whereDate('ends_on', '>=', $start->toDateString())
            ->first();

        if ($clash !== null) {
            throw new LeaveDenied(($own ? 'You already have' : $person->name.' already has').' leave on those dates ('.$clash->period().'). Cancel it first or choose other dates.');
        }

        if ($own && $attachment === null && $rule->attachmentNeededFor($days)) {
            throw new LeaveDenied($rule->label.($rule->attachmentOverDays > 0 ? ' of more than '.self::days((float) $rule->attachmentOverDays) : '').' needs a supporting document, such as a medical certificate. Attach it as a PDF, JPG or PNG.');
        }

        if (! $rule->isCompOff() && $rule->needsBalance && $this->rules()['refuse_beyond_balance']) {
            $line = $this->balance($person, $start->year)[$rule->key] ?? null;
            $free = $line === null ? null : $line['available'] - $line['waiting'];

            if ($free !== null && $days > $free + 1e-9) {
                throw new LeaveDenied(($own ? 'You have ' : $person->name.' has ').self::days(max(0.0, $free)).' of '.lcfirst($rule->label).' to use in '.$start->year.', and this request needs '.self::days($days).'.');
            }
        }

        $steps = collect();

        try {
            $request = DB::transaction(function () use ($person, $rule, $start, $end, $halfDay, $days, $input, $attachment, $onBehalfBy, $replacement, &$steps): LeaveRequest {
                $request = $person->leaveRequests()->create([
                    'requested_by' => $onBehalfBy?->id,
                    'replacement_id' => $replacement?->id,
                    'type' => $rule->key,
                    'starts_on' => $start->toDateString(),
                    'ends_on' => $end->toDateString(),
                    'half_day' => $halfDay,
                    'days' => $days,
                    'reason' => $input['reason'] ?? null,
                    'status' => LeaveStatus::Pending,
                ]);

                if ($rule->isCompOff()) {
                    $this->compOff->allocate($request->setRelation('user', $person));
                }

                if ($attachment !== null) {
                    $this->scanner->assertClean((string) $attachment->getRealPath());
                    $request->update(['document_id' => $this->store->storeUpload($attachment, 'leave_attachment', $request, $onBehalfBy ?? $person)->id]);
                }

                $steps = $this->chain->start($request, $person);

                return $request;
            });
        } catch (InvalidDocument $invalid) {
            throw new LeaveDenied('The request was not sent because the document was not kept: '.$invalid->getMessage());
        }

        $this->audit->record('leave_requested', $onBehalfBy ?? $person, 'leave_request', $request->id, null, $this->facts($request) + ['attachment' => $request->document_id !== null]);

        if ($steps->isNotEmpty()) {
            $deciders = $this->chain->approvers($steps->first(), $person)->reject(fn (User $decider): bool => $decider->id === $onBehalfBy?->id)->values();
        } else {
            $deciders = $this->managerStep->withDelegates($deciders, $person);
        }

        if ($onBehalfBy !== null) {
            $person->notify(new HrNotice(
                HrNotice::LEAVE_ON_BEHALF,
                'HR asked for leave for you',
                $rule->label.', '.$request->period().' ('.self::days($days).'), asked for by '.$onBehalfBy->name.'. It goes to '.$deciders->pluck('name')->join(', ', ' or ').'. You can cancel it on HR Centre if it is wrong.',
                route('hr.index').'#me',
            ));
        }

        foreach ($deciders->reject(fn (User $decider): bool => $decider->id === $onBehalfBy?->id) as $decider) {
            $decider->notify(new HrNotice(
                HrNotice::LEAVE_REQUESTED,
                $own ? 'Leave request from '.$person->name : 'Leave request for '.$person->name,
                $rule->label.', '.$request->period().' ('.self::days($days).')'.($own ? '' : ', asked for by '.$onBehalfBy->name.' in HR on their behalf').($replacement ? ', covered by '.$replacement->name : '').'. Approve or decline it on HR Centre.',
                route('hr.index').'#decide',
            ));
        }

        if ($replacement !== null) {
            app(LeaveCover::class)->asked($request->setRelation('user', $person)->setRelation('replacement', $replacement));
        }

        return $request;
    }

    /**
     * The limits a kind of leave puts on who may take it and for how long.
     *
     * @throws LeaveDenied naming the limit that is not met
     */
    private function assertEligible(User $person, LeaveRule $rule, CarbonImmutable $start, float $days, bool $own = true): void
    {
        if ($rule->maxDays !== null && $days > $rule->maxDays) {
            throw new LeaveDenied($rule->label.' is limited to '.self::days($rule->maxDays).' in one request, and these dates come to '.self::days($days).'.');
        }

        if ($rule->gender !== null && $person->employeeProfile?->gender !== $rule->gender) {
            throw new LeaveDenied($rule->label.' is for '.$rule->gender.' staff. '.($own ? 'If your file is wrong or incomplete, ask HR to correct it.' : 'Check the gender on '.$person->name.'\'s file.'));
        }

        if ($rule->minServiceMonths !== null && $rule->minServiceMonths > 0) {
            $joined = $person->employeeProfile?->joined_on ?? $person->staffProfile?->joined_on;

            if ($joined === null) {
                throw new LeaveDenied($rule->label.' needs '.$rule->minServiceMonths.' months of service, and '.($own ? 'your joining date is not on your file. Ask HR to add it.' : 'the joining date is not on '.$person->name.'\'s file. Add it first.'));
            }

            $from = CarbonImmutable::parse($joined->format('Y-m-d'))->addMonthsNoOverflow($rule->minServiceMonths);

            if ($start->lessThan($from)) {
                throw new LeaveDenied($rule->label.' is open after '.$rule->minServiceMonths.' months of service: for '.($own ? 'you' : $person->name).', from '.$from->format('j M Y').'.');
            }
        }
    }

    public function decide(LeaveRequest $request, User $actor, bool $approve, ?string $note = null): LeaveRequest
    {
        if (! $this->access->canDecide($actor, $request)) {
            throw new LeaveDenied($request->isOnBehalf()
                ? 'HR asked for this leave on their behalf, so their manager decides it.'
                : 'Only the person\'s manager or HR decides this request.');
        }

        if ($request->status !== LeaveStatus::Pending) {
            throw new LeaveDenied('This request was already '.strtolower($request->status->label()).'.');
        }

        $chained = $this->chain->isChained($request);
        $step = $chained ? $this->chain->current($request) : null;
        $standIn = $chained ? $this->chain->standIn($actor, $request, $step) : ($request->user === null ? null : $this->managerStep->standIn($actor, $request->user, ManagerStep::LEAVE, $request->id));
        $onBehalfOf = $standIn === null ? null : ($step?->approver_id ?? $request->user?->reports_to_id);
        $onBehalfName = $onBehalfOf === null ? null : User::query()->whereKey($onBehalfOf)->value('name');

        if ($standIn !== null) {
            $this->managerStep->record(ManagerStep::LEAVE, $request->id, $actor, $standIn, $onBehalfOf, $step === null ? ManagerStep::STEP : 'step-'.$step->position);
        }

        if ($chained && $approve && ! $this->chain->isLast($request)) {
            return $this->approveStep($request, $actor, $note, $standIn, $onBehalfOf);
        }

        if ($chained) {
            $this->chain->close($request, $actor, $approve);
        }

        $before = $this->facts($request);
        $request->update([
            'status' => $approve ? LeaveStatus::Approved : LeaveStatus::Declined,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        if (! $approve) {
            $this->compOff->release($request);
        }

        if ($request->replacement_id !== null) {
            $approve ? app(LeaveCover::class)->start($request, $actor) : app(LeaveCover::class)->stop($request, $actor);
        }

        $this->audit->record($approve ? 'leave_approved' : 'leave_declined', $actor, 'leave_request', $request->id, $before, $this->facts($request) + ($standIn === null ? [] : ['on_behalf_of' => $onBehalfOf, 'via' => $standIn]));
        $by = $actor->name.ManagerStep::phrase($standIn, $onBehalfName);

        $request->user?->notify(new HrNotice(
            HrNotice::LEAVE_DECIDED,
            'Leave '.($approve ? 'approved' : 'declined'),
            $request->type->label().', '.$request->period().', '.($approve ? 'approved' : 'declined').' by '.$by.($note ? ': '.$note : '.'),
            route('hr.index'),
        ));

        if ($request->isOnBehalf() && $request->requested_by !== $actor->id) {
            $request->requester?->notify(new HrNotice(
                HrNotice::LEAVE_DECIDED,
                'Leave for '.$request->user?->name.' '.($approve ? 'approved' : 'declined'),
                $request->type->label().', '.$request->period().', '.($approve ? 'approved' : 'declined').' by '.$by.($note ? ': '.$note : '.'),
                route('hr.index').'#on-behalf',
            ));
        }

        return $request;
    }

    /**
     * Approves one step of a chained request that has more to go: the request stays waiting, and the next step's
     * approvers are told.
     */
    private function approveStep(LeaveRequest $request, User $actor, ?string $note, ?string $standIn, ?int $onBehalfOf): LeaveRequest
    {
        $step = $this->chain->close($request, $actor, true);
        $next = $this->chain->current($request);
        $person = $request->user;

        $this->audit->record('leave_step_approved', $actor, 'leave_request', $request->id, null, $this->facts($request) + [
            'step' => $step?->position, 'step_type' => $step?->type, 'note' => $note,
        ] + ($standIn === null ? [] : ['on_behalf_of' => $onBehalfOf, 'via' => $standIn]));

        if ($next !== null && $person !== null) {
            foreach ($this->chain->approvers($next, $person)->reject(fn (User $decider): bool => in_array($decider->id, [$actor->id, $request->requested_by], true)) as $decider) {
                $decider->notify(new HrNotice(
                    HrNotice::LEAVE_REQUESTED,
                    'Leave request from '.$person->name,
                    $request->type->label().', '.$request->period().' ('.self::days($request->days).'), approved by '.$actor->name.' at the step before. Approve or decline it on HR Centre.',
                    route('hr.index').'#decide',
                ));
            }
        }

        return $request;
    }

    /**
     * The person withdraws a request that is waiting, or approved leave that has not started where they work; their HR
     * may cancel any of their leave. Someone in HR cancelling their own leave is only the person (OwnRecord).
     */
    public function cancel(LeaveRequest $request, User $actor): LeaveRequest
    {
        $own = $request->user_id === $actor->id;
        $person = $request->user;
        $isTheirHr = $person !== null && $this->ownRecord->mayKeep($actor, $person) && $this->access->managesPerson($actor, $person);

        if (! $own && ! $isTheirHr) {
            throw new LeaveDenied('Only the person who asked, or their HR, cancels a request.');
        }

        $open = $request->status === LeaveStatus::Pending
            || ($request->status === LeaveStatus::Approved && ($isTheirHr || $request->starts_on->greaterThan($this->todayFor($person))));

        if (! $open) {
            throw new LeaveDenied('This leave can no longer be cancelled here. Ask HR.');
        }

        $before = $this->facts($request);
        $request->update(['status' => LeaveStatus::Cancelled]);
        $this->chain->closeAll($request);
        $this->compOff->release($request);

        if ($request->replacement_id !== null) {
            app(LeaveCover::class)->stop($request, $actor);
        }

        $this->audit->record('leave_cancelled', $actor, 'leave_request', $request->id, $before, $this->facts($request));

        return $request;
    }

    /**
     * Annual and sick leave for one person in a year, and any other kind HR gave a yearly allowance for their country.
     *
     * `allowance` is what the year gives: the yearly figure, plus anything carried forward or adjusted. `left` is the
     * allowance less approved leave. With monthly accrual on, annual leave is earned a twelfth at the start of each
     * month and someone who joined during the year earns only from their joining month, so `available` (earned so far
     * plus adjustments, less approved leave) can be below `left`; with accrual off the two are the same.
     *
     * The annual figure is the person's own, else the one HR entered for their company or country, else their grade's,
     * else the one HR entered for everyone, else the general one. An adjustment counts only once it is approved.
     *
     * @param  Collection<int, LeaveRequest>|null  $requests  The person's requests when already loaded.
     * @param  Collection<int, LeaveAdjustment>|null  $adjustments  Their adjustments for the year when already loaded.
     * @return array<string, array{label: string, allowance: float, adjusted: float, earned: float, taken: float, waiting: float, left: float, available: float}>
     */
    public function balance(User $person, int $year, ?Collection $requests = null, ?Collection $adjustments = null): array
    {
        $requests ??= $person->leaveRequests()->whereYear('starts_on', $year)->get();
        $adjustments ??= $person->leaveAdjustments()->where('year', $year)->get();
        $rules = $this->types->for($person);
        $general = $this->allowances();
        $yearly = [
            LeaveType::Annual->value => $this->yearlyAnnualDays($person, $rules),
            LeaveType::Sick->value => $rules[LeaveType::Sick->value]->allowance ?? $general['sick'],
        ];

        foreach ($rules as $key => $rule) {
            if (! isset($yearly[$key]) && $rule->allowance !== null && ! $rule->isCompOff()) {
                $yearly[$key] = $rule->allowance;
            }
        }

        $accrues = $this->policy()['accrual'];
        $joined = $person->employeeProfile?->joined_on ?? $person->staffProfile?->joined_on;
        $today = $this->todayFor($person);
        $balance = [];

        foreach ($yearly as $key => $days) {
            $ofType = $requests->filter(fn (LeaveRequest $r): bool => $r->type->value === $key && $r->starts_on->year === $year);
            $taken = (float) $ofType->where('status', LeaveStatus::Approved)->sum('days');
            $waiting = (float) $ofType->where('status', LeaveStatus::Pending)->sum('days');
            $adjusted = (float) $adjustments
                ->filter(fn (LeaveAdjustment $a): bool => $a->type->value === $key && $a->year === $year && $a->status === LeaveAdjustment::APPROVED)
                ->sum('days');

            $entitled = (float) $days;
            $earned = (float) $days;

            if ($accrues && $key === LeaveType::Annual->value) {
                $firstMonth = $joined === null || (int) $joined->format('Y') < $year ? 1 : ((int) $joined->format('Y') > $year ? 13 : (int) $joined->format('n'));
                $throughMonth = $today->year > $year ? 12 : ($today->year < $year ? 0 : $today->month);
                $entitled = self::halves($days * (13 - $firstMonth) / 12);
                $earned = min($entitled, self::halves($days * max(0, $throughMonth - $firstMonth + 1) / 12));
            }

            $balance[$key] = [
                'label' => $rules[$key]->label,
                'allowance' => $entitled + $adjusted,
                'adjusted' => $adjusted,
                'earned' => $earned,
                'taken' => $taken,
                'waiting' => $waiting,
                'left' => $entitled + $adjusted - $taken,
                'available' => $earned + $adjusted - $taken,
            ];
        }

        return $balance;
    }

    /**
     * A person's annual leave days for a full year: their own figure, else the annual leave HR entered for their
     * company or country (the statutory figure there), else their grade's, else the annual leave HR entered for
     * everyone, else the general setting. A grade is group-wide, so it never overrides what a country or company sets;
     * with no country or company figure entered, the grade decides as it always has.
     *
     * @param  array<string, LeaveRule>|null  $rules  The person's leave rules, when already looked up.
     */
    public function yearlyAnnualDays(User $person, ?array $rules = null): float
    {
        $rules ??= $this->types->for($person);
        $annual = $rules[LeaveType::Annual->value];
        $local = $annual->isLocal() ? $annual->allowance : null;

        return (float) ($person->employeeProfile?->annual_leave_days
            ?? $local
            ?? $this->organisation->annualLeaveDays($person)
            ?? $annual->allowance
            ?? $this->allowances()['annual']);
    }

    /**
     * Records days added to, or taken off, a person's annual leave for a year, by their HR. A pending one counts only
     * once approved.
     */
    public function adjust(User $person, int $year, float $days, ?string $note, User $actor, string $kind = LeaveAdjustment::KIND_MANUAL, string $status = LeaveAdjustment::APPROVED): LeaveAdjustment
    {
        $this->access->authorizePerson($actor, $person);
        $adjustment = $person->leaveAdjustments()->create([
            'year' => $year,
            'type' => LeaveType::Annual,
            'kind' => $kind,
            'days' => $days,
            'note' => $note,
            'status' => $status,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('leave_adjusted', $actor, 'user', $person->id, null, ['year' => $year, 'days' => $days, 'kind' => $kind, 'note' => $note, 'status' => $status]);

        return $adjustment;
    }

    public function removeAdjustment(LeaveAdjustment $adjustment, User $actor): void
    {
        if ($adjustment->user === null) {
            $this->access->authorizeGroup($actor);
        } else {
            $this->access->authorizePerson($actor, $adjustment->user);
        }
        $this->audit->record('leave_adjustment_removed', $actor, 'user', $adjustment->user_id, ['year' => $adjustment->year, 'days' => $adjustment->days, 'kind' => $adjustment->kind]);
        $adjustment->delete();
    }

    /**
     * Carries each person's unused annual leave from the year before into $year, up to the most the policy allows.
     * Done once per person and year, so running it again adds nothing; people with nothing left get nothing. When
     * carried-forward leave needs approval, each one waits as pending and counts only once HR approves it.
     *
     * It reaches the people the actor does HR for (everyone, for HR of the whole group), or only those of one company
     * with its branches when a company is given. People are read a few hundred at a time, with their leave and
     * adjustments of the year before loaded per batch.
     *
     * @return int How many people had leave carried forward.
     *
     * @throws LeaveDenied when no carry-forward limit is set, or the company is outside the people the actor looks after
     */
    public function carryForward(int $year, User $actor, ?HrCompany $company = null): int
    {
        $max = $this->policy()['carry_max'];

        if ($max <= 0) {
            throw new LeaveDenied('Set the most days that can be carried forward first.');
        }

        if ($company !== null && ! $this->access->managesCompany($actor, $company)) {
            throw new LeaveDenied($company->name.' is outside the people you look after.');
        }

        $scope = $this->access->managed($actor);

        if ($scope->isEmpty()) {
            throw new LeaveDenied('Only HR carries leave forward.');
        }

        $carried = 0;
        $status = $this->rules()['carry_needs_approval'] ? LeaveAdjustment::PENDING : LeaveAdjustment::APPROVED;
        $done = array_flip(LeaveAdjustment::query()->where('year', $year)->where('kind', LeaveAdjustment::KIND_CARRY)->pluck('user_id')->all());
        $this->types->forget();
        $people = $scope->constrainUsers(Departments::staff(User::query()))
            ->when($company !== null, fn ($query) => $query->whereIn('users.id', fn ($profiles) => $profiles
                ->select('user_id')->from('employee_profiles')->whereIn('company_id', self::withBranches($company))))
            ->with(['employeeProfile', 'staffProfile']);

        $people->chunkById(200, function (Collection $batch) use ($year, $actor, $max, $status, $done, &$carried): void {
            $batch = $batch->reject(fn (User $person): bool => isset($done[$person->id]))->values();
            $ids = $batch->pluck('id')->all();
            $requests = LeaveRequest::query()->whereIn('user_id', $ids)->whereYear('starts_on', $year - 1)->get()->groupBy('user_id');
            $adjustments = LeaveAdjustment::query()->whereIn('user_id', $ids)->where('year', $year - 1)->get()->groupBy('user_id');

            foreach ($batch as $person) {
                $left = $this->balance($person, $year - 1, $requests->get($person->id, collect()), $adjustments->get($person->id, collect()))['annual']['left'];
                $days = min($max, self::halves($left));

                if ($days > 0) {
                    $this->adjust($person, $year, $days, 'Carried forward from '.($year - 1), $actor, LeaveAdjustment::KIND_CARRY, $status);
                    $carried++;
                }
            }
        }, 'users.id', 'id');

        return $carried;
    }

    /**
     * A company's id with the ids of every branch under it, however deep.
     *
     * @return list<int>
     */
    private static function withBranches(HrCompany $company): array
    {
        $ids = [$company->id];
        $parents = [$company->id];

        while ($parents !== []) {
            $children = HrCompany::query()->whereIn('parent_id', $parents)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = array_merge($ids, $children);
            $parents = $children;
        }

        return $ids;
    }

    /**
     * The carried-forward leave waiting for HR's approval, oldest first: everyone's, or only that of the people the
     * actor does HR for when an actor is given.
     *
     * @return Collection<int, LeaveAdjustment>
     */
    public function carryWaiting(?User $actor = null): Collection
    {
        $query = LeaveAdjustment::query()
            ->where('kind', LeaveAdjustment::KIND_CARRY)
            ->where('status', LeaveAdjustment::PENDING);

        if ($actor !== null) {
            $this->access->managed($actor)->constrainByUser($query, 'user_id');
        }

        return $query
            ->with(['user:id,name', 'user.employeeProfile:id,user_id,company_id'])
            ->orderBy('year')
            ->orderBy('id')
            ->get();
    }

    /** The person's HR approves or declines their carried-forward leave. Nobody decides their own. */
    public function decideCarry(LeaveAdjustment $adjustment, User $actor, bool $approve): LeaveAdjustment
    {
        $person = $adjustment->user;

        if ($person === null || ! $this->access->managesPerson($actor, $person)) {
            throw new LeaveDenied('Only their HR approves carried-forward leave.');
        }

        if ($adjustment->kind !== LeaveAdjustment::KIND_CARRY || $adjustment->status !== LeaveAdjustment::PENDING) {
            throw new LeaveDenied('This carried-forward leave is not waiting for approval.');
        }

        if ($adjustment->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR decides your own carried-forward leave.');
        }

        $adjustment->update(['status' => $approve ? LeaveAdjustment::APPROVED : LeaveAdjustment::DECLINED]);
        $this->audit->record('leave_carry_'.($approve ? 'approved' : 'declined'), $actor, 'user', $adjustment->user_id, ['status' => LeaveAdjustment::PENDING], ['year' => $adjustment->year, 'days' => $adjustment->days, 'status' => $adjustment->status]);

        return $adjustment;
    }

    /**
     * HR approves or declines every waiting carried-forward leave at once, except their own.
     *
     * @return int How many were decided.
     */
    public function decideAllCarry(User $actor, bool $approve): int
    {
        $decided = 0;

        foreach ($this->carryWaiting($actor) as $adjustment) {
            if ($adjustment->user_id !== $actor->id) {
                $this->decideCarry($adjustment, $actor, $approve);
                $decided++;
            }
        }

        return $decided;
    }

    /** Rounded down to the half day. */
    private static function halves(float $days): float
    {
        return floor($days * 2 + 1e-9) / 2;
    }

    /** "1 day", "2.5 days". */
    public static function days(float $days): string
    {
        return rtrim(rtrim(number_format($days, 1), '0'), '.').' day'.($days === 1.0 ? '' : 's');
    }

    /**
     * Who is told about a new request: the reporting manager, or the HR people who look after the person when they
     * have none. When the person is the only one in HR for themselves, the administrators are told instead, so a
     * request never waits unseen.
     *
     * @return Collection<int, User>
     */
    public function deciders(User $person): Collection
    {
        $manager = $person->reportsTo;

        if ($manager !== null && $manager->is_active) {
            return collect([$manager]);
        }

        $others = fn (Collection $people): Collection => $people->reject(fn (User $user): bool => $user->id === $person->id)->values();
        $hr = $others($this->access->hrPeople(about: $person));

        return $hr->isNotEmpty() ? $hr : $others($this->access->hrPeople(withAdministrators: true, about: $person));
    }

    /**
     * Who decides leave HR asks for on someone's behalf: their reporting manager. Without one, someone else in HR, or
     * an administrator: never the one who asked.
     *
     * @return Collection<int, User>
     *
     * @throws LeaveDenied when nobody could decide it, so it would wait unseen
     */
    public function behalfDeciders(User $person, User $asker): Collection
    {
        $manager = $person->reportsTo;

        if ($manager !== null && $manager->is_active) {
            $deciders = collect([$manager]);
        } else {
            $others = fn (Collection $people): Collection => $people->reject(fn (User $user): bool => in_array($user->id, [$person->id, $asker->id], true))->values();
            $deciders = $others($this->access->hrPeople(about: $person));
            $deciders = $deciders->isNotEmpty() ? $deciders : $others($this->access->hrPeople(withAdministrators: true, about: $person));
        }

        if ($deciders->isEmpty()) {
            throw new LeaveDenied('Nobody else can approve this. Set who '.$person->name.' reports to on Team first.');
        }

        return $deciders->values();
    }

    /** @return array<string, mixed> */
    private function facts(LeaveRequest $request): array
    {
        return [
            'user_id' => $request->user_id,
            ...($request->isOnBehalf() ? ['requested_by' => $request->requested_by] : []),
            'type' => $request->type->value,
            'starts_on' => $request->starts_on->toDateString(),
            'ends_on' => $request->ends_on->toDateString(),
            'days' => $request->days,
            'status' => $request->status->value,
        ];
    }
}
