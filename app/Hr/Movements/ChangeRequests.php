<?php

namespace App\Hr\Movements;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Hr\Org\StaffFile;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeeDependant;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Changes people ask for on their own staff file: personal and contact details, bank details, a dependant. People in
 * HR also ask for changes to their own job details and pay. HR decides for everyone else; someone in HR is decided by
 * their reporting manager, or by someone else in HR when they have none. An administrator may decide any but their own.
 * The proposal is kept encrypted and nothing on the file changes until it is approved. What was proposed never goes
 * into the audit log or a notice.
 */
final class ChangeRequests
{
    /** What a person may propose about themselves, by kind. */
    public const FIELDS = [
        'personal' => ['work_email', 'marital_status', 'nationality', 'date_of_birth', 'gender'],
        'bank' => ['bank_name', 'bank_account'],
        'dependant' => ['action', 'dependant_id', 'name', 'relation', 'date_of_birth', 'is_nominee'],
        'job' => [...Organisation::PLACE_FIELDS, ...self::EMPLOYMENT_FIELDS],
        'pay' => ['effective_on', 'currency', 'basic', 'housing', 'transport', 'other', 'reason'],
    ];

    /** The part of a job request kept on the employee file rather than with the place in the organisation. */
    private const EMPLOYMENT_FIELDS = ['employee_no', 'joined_on', 'probation_ends_on', 'annual_leave_days'];

    public const FIELD_LABELS = [
        'work_email' => 'Work email',
        'marital_status' => 'Marital status',
        'nationality' => 'Nationality',
        'date_of_birth' => 'Date of birth',
        'gender' => 'Gender',
        'bank_name' => 'Bank',
        'bank_account' => 'IBAN or account number',
        'action' => 'What to do',
        'dependant_id' => 'Dependant',
        'name' => 'Name',
        'relation' => 'Relation',
        'is_nominee' => 'Nominee',
        'company_id' => 'Company or branch',
        'grade_id' => 'Grade',
        'cost_centre_id' => 'Cost centre',
        'designation' => 'Designation',
        'employment_type' => 'Employment type',
        'dotted_line_id' => 'Also answers to',
        'hr_partner_id' => 'HR partner',
        'employee_no' => 'Employee no.',
        'joined_on' => 'Joined on',
        'probation_ends_on' => 'Probation ends on',
        'annual_leave_days' => 'Annual leave days',
        'effective_on' => 'From',
        'currency' => 'Currency',
        'basic' => 'Basic, a month',
        'housing' => 'Housing, a month',
        'transport' => 'Transport, a month',
        'other' => 'Other, a month',
        'reason' => 'What for',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly StaffFile $files,
        private readonly EmployeeFiles $employeeFiles,
        private readonly Organisation $organisation,
        private readonly Pay $pay,
    ) {}

    /**
     * The kinds of change a person may ask for about themselves.
     *
     * @return list<string>
     */
    public function kindsFor(User $person): array
    {
        return array_values(array_diff(array_keys(self::FIELDS), $this->access->manages($person) ? [] : EmployeeChangeRequest::HR_KINDS));
    }

    /** The reporting manager who decides for someone in HR, or null when HR decides. */
    public function managerFor(User $person): ?User
    {
        if (! $this->access->manages($person)) {
            return null;
        }

        // Read afresh: a page may have loaded the manager with only their name.
        return $person->reports_to_id === null || $person->reports_to_id === $person->id
            ? null
            : User::query()->whereKey($person->reports_to_id)->where('is_active', true)->first();
    }

    /** Who a person's request goes to, in words: "HR" or their manager's name. */
    public function goesTo(User $person): string
    {
        return $this->managerFor($person)?->name ?? ($this->access->manages($person) ? 'someone else in HR, or an administrator' : 'HR');
    }

    /** Why this person may not decide the request, or null when they may. */
    public function blocked(EmployeeChangeRequest $request, User $actor): ?string
    {
        $person = $request->user;
        $manager = $person === null ? null : $this->managerFor($person);

        return match (true) {
            $actor->id === $request->user_id => $manager === null
                ? 'This is your own request, so someone else in HR, or an administrator, decides it.'
                : 'This is your own request, so your manager, '.$manager->name.', decides it.',
            $manager === null && $person !== null && ! $this->access->managesPerson($actor, $person) => $this->access->manages($actor) ? 'HR who looks after '.$person->name.' decides this request.' : 'HR decides this request.',
            $manager === null && $person !== null && in_array($request->kind, ['pay', 'bank'], true) && ! $this->access->seesPayOf($actor, $person) => 'This request shows pay or bank details, and your HR access does not include pay. HR whose access includes pay decides it.',
            $manager === null => $this->access->manages($actor) ? null : 'HR decides this request.',
            $actor->id === $manager->id, $actor->role === Role::Administrator => null,
            default => $person->name.' is in HR, so their manager, '.$manager->name.', decides this.',
        };
    }

    /**
     * The requests from people in HR that wait for this person as their manager, with what each one proposes.
     *
     * @return Collection<int, array{request: EmployeeChangeRequest, lines: list<array{label: string, value: string}>, blocked: null}>
     */
    public function waitingForManager(User $manager): Collection
    {
        return EmployeeChangeRequest::query()
            ->where('status', EmployeeChangeRequest::PENDING)
            ->whereHas('user', fn ($query) => $query->where('reports_to_id', $manager->id))
            ->with('user.employeeProfile')
            ->orderBy('id')
            ->get()
            ->filter(fn (EmployeeChangeRequest $request): bool => $this->managerFor($request->user)?->id === $manager->id)
            ->map(fn (EmployeeChangeRequest $request): array => ['request' => $request, 'lines' => $this->lines($request, $manager), 'blocked' => null])
            ->values();
    }

    /**
     * Stores what a person proposes about their own file and tells whoever decides it. Only what differs from the file is kept.
     *
     * @param  array<string, mixed>  $input  The FIELDS of that kind.
     */
    public function propose(User $person, string $kind, array $input, User $actor): EmployeeChangeRequest
    {
        if ($actor->id !== $person->id) {
            throw new LeaveDenied('People ask for changes to their own file. HR changes a file directly.');
        }

        if (! in_array($kind, $this->kindsFor($person), true)) {
            throw new LeaveDenied('HR changes this for you. Ask them to.');
        }

        $proposal = [];

        foreach (self::FIELDS[$kind] ?? [] as $field) {
            if (array_key_exists($field, $input)) {
                $proposal[$field] = $input[$field] === '' ? null : $input[$field];
            }
        }

        if ($kind === 'dependant') {
            $proposal = $this->dependantProposal($person, $proposal);
        } elseif ($kind !== 'pay') {
            $profile = EmployeeProfile::query()->where('user_id', $person->id)->first();
            $proposal = array_filter($proposal, function (mixed $value, string $field) use ($profile): bool {
                $now = $profile?->{$field};

                return ! self::same($value, $field === 'employment_type' ? $now ?? 'employee' : $now);
            }, ARRAY_FILTER_USE_BOTH);
        }

        if ($proposal === []) {
            throw new LeaveDenied('Nothing is different from what your file already holds.');
        }

        if ($kind !== 'dependant' && EmployeeChangeRequest::query()->where('user_id', $person->id)->where('kind', $kind)->where('status', EmployeeChangeRequest::PENDING)->exists()) {
            throw new LeaveDenied('You already have a request like this waiting for '.$this->goesTo($person).'. Withdraw it first to send a new one.');
        }

        $request = EmployeeChangeRequest::query()->create([
            'user_id' => $person->id,
            'kind' => $kind,
            'proposal' => json_encode($proposal),
            'status' => EmployeeChangeRequest::PENDING,
        ]);

        $this->audit->record('employee_change_requested', $actor, 'employee_change_request', $request->id, null, ['user_id' => $person->id, 'kind' => $kind, 'fields' => array_keys($proposal)]);

        $manager = $this->managerFor($person);

        foreach ($this->deciders($person) as $member) {
            $member->notify(new HrNotice(
                HrNotice::CHANGE_REQUESTED,
                $person->name.' asks to change their '.lcfirst(EmployeeChangeRequest::KINDS[$kind]),
                'Check what they propose and approve or decline it on '.($manager === null ? 'Movements' : 'HR Centre').'.',
                $manager === null ? route('hr.movements.index').'#change-requests' : route('hr.index').'#decide-changes',
            ));
        }

        return $request;
    }

    /** Approves a request and writes it to the file through the service that keeps it. */
    public function approve(EmployeeChangeRequest $request, ?string $note, User $actor): EmployeeChangeRequest
    {
        $this->assertMayDecide($request, $actor);
        $person = $request->user()->firstOrFail();
        $proposal = $request->proposed();

        DB::transaction(function () use ($request, $person, $proposal, $note, $actor): void {
            match ($request->kind) {
                'personal' => $this->files->savePersonal($person, $proposal, $actor, approved: true),
                'bank' => $this->files->saveBank($person, $proposal, $actor, approved: true),
                'dependant' => $this->applyDependant($person, $proposal, $actor),
                'job' => $this->applyJob($person, $proposal, $actor),
                'pay' => $this->pay->record($person, $proposal, $actor, approved: true),
            };

            $request->update([
                'status' => EmployeeChangeRequest::APPROVED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note === '' ? null : $note,
            ]);
        });

        $this->audit->record('employee_change_approved', $actor, 'employee_change_request', $request->id, null, ['user_id' => $person->id, 'kind' => $request->kind]);
        $this->tell($request, $person, 'approved', 'Your file is updated.'.($request->decision_note ? ' '.$request->decision_note : ''));

        return $request;
    }

    public function decline(EmployeeChangeRequest $request, string $note, User $actor): EmployeeChangeRequest
    {
        $this->assertMayDecide($request, $actor);
        $person = $request->user()->firstOrFail();

        $request->update([
            'status' => EmployeeChangeRequest::DECLINED,
            'decided_by' => $actor->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        $this->audit->record('employee_change_declined', $actor, 'employee_change_request', $request->id, null, ['user_id' => $person->id, 'kind' => $request->kind]);
        $this->tell($request, $person, 'declined', $note);

        return $request;
    }

    /** The person withdraws their own request while it waits. */
    public function withdraw(EmployeeChangeRequest $request, User $actor): EmployeeChangeRequest
    {
        if ($actor->id !== $request->user_id) {
            throw new LeaveDenied('Only the person who asked withdraws a request.');
        }

        $this->assertPending($request);
        $request->update(['status' => EmployeeChangeRequest::CANCELLED]);
        $this->audit->record('employee_change_withdrawn', $actor, 'employee_change_request', $request->id, null, ['user_id' => $request->user_id, 'kind' => $request->kind]);

        return $request;
    }

    /**
     * A person's own requests still waiting, oldest first.
     *
     * @return Collection<int, EmployeeChangeRequest>
     */
    public function waitingOf(User $person): Collection
    {
        return EmployeeChangeRequest::query()->where('user_id', $person->id)->where('status', EmployeeChangeRequest::PENDING)->orderBy('id')->get();
    }

    /**
     * Whether this viewer may read what a request proposes. Pay and bank requests are read by the person, HR whose
     * access includes their pay, and the manager who decides a request from someone in HR; everything else by anyone
     * shown the request.
     */
    public function mayReadValues(EmployeeChangeRequest $request, User $viewer): bool
    {
        $person = $request->user;

        return ! in_array($request->kind, ['pay', 'bank'], true)
            || $person === null
            || $viewer->id === $person->id
            || $this->access->seesPayOf($viewer, $person)
            || $this->managerFor($person)?->id === $viewer->id;
    }

    /**
     * A proposal as label and value pairs, for the person who made it and for HR. Given a viewer who may not read
     * pay and bank details, such a request reads as one line that says so.
     *
     * @return list<array{label: string, value: string}>
     */
    public function lines(EmployeeChangeRequest $request, ?User $viewer = null): array
    {
        if ($viewer !== null && ! $this->mayReadValues($request, $viewer)) {
            return [['label' => 'Pay and bank details', 'value' => 'Your HR access does not include pay.']];
        }

        $lines = [];

        foreach ($request->proposed() as $field => $value) {
            $lines[] = [
                'label' => self::FIELD_LABELS[$field] ?? $field,
                'value' => match (true) {
                    $value === null || $value === '' => 'Blank',
                    $field === 'marital_status' => EmployeeProfile::MARITAL_STATUSES[$value] ?? (string) $value,
                    $field === 'gender' => EmployeeProfile::GENDERS[$value] ?? (string) $value,
                    $field === 'relation' => EmployeeDependant::RELATIONS[$value] ?? (string) $value,
                    $field === 'action' => ['add' => 'Add', 'change' => 'Change', 'remove' => 'Remove'][$value] ?? (string) $value,
                    $field === 'is_nominee' => $value ? 'Yes' : 'No',
                    $field === 'employment_type' => EmployeeProfile::EMPLOYMENT_TYPES[$value] ?? (string) $value,
                    $field === 'company_id' => HrCompany::query()->whereKey($value)->value('name') ?? 'No longer there',
                    $field === 'grade_id' => HrGrade::query()->whereKey($value)->value('name') ?? 'No longer there',
                    $field === 'cost_centre_id' => HrCostCentre::query()->whereKey($value)->value('name') ?? 'No longer there',
                    $field === 'dotted_line_id', $field === 'hr_partner_id' => User::query()->whereKey($value)->value('name') ?? 'No longer there',
                    in_array($field, ['basic', 'housing', 'transport', 'other'], true) => number_format((float) $value, 2),
                    in_array($field, ['joined_on', 'probation_ends_on', 'effective_on', 'date_of_birth'], true) => CarbonImmutable::parse($value)->format('j M Y'),
                    $field === 'dependant_id' => EmployeeDependant::query()->whereKey($value)->value('name') ?? 'No longer on file',
                    default => (string) $value,
                },
            ];
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    private function dependantProposal(User $person, array $proposal): array
    {
        $action = $proposal['action'] ?? 'add';

        if ($action === 'add') {
            unset($proposal['dependant_id']);
        } elseif (! EmployeeDependant::query()->whereKey($proposal['dependant_id'] ?? 0)->where('user_id', $person->id)->exists()) {
            throw new LeaveDenied('Choose one of your own dependants.');
        }

        if ($action !== 'remove' && (($proposal['name'] ?? null) === null || ($proposal['relation'] ?? null) === null)) {
            throw new LeaveDenied('Give the dependant\'s name and relation.');
        }

        return $action === 'remove' ? ['action' => 'remove', 'dependant_id' => (int) $proposal['dependant_id']] : ['action' => $action, ...$proposal];
    }

    /**
     * @param  array<string, mixed>  $proposal
     */
    private function applyDependant(User $person, array $proposal, User $actor): void
    {
        $dependant = ($proposal['action'] ?? 'add') === 'add'
            ? null
            : EmployeeDependant::query()->whereKey($proposal['dependant_id'] ?? 0)->where('user_id', $person->id)->first();

        if (($proposal['action'] ?? 'add') !== 'add' && $dependant === null) {
            throw new LeaveDenied('That dependant is no longer on the file. Decline the request instead.');
        }

        if ($proposal['action'] === 'remove') {
            $this->files->removeDependant($dependant, $actor, approved: true);

            return;
        }

        $this->files->saveDependant($person, $dependant, [
            'name' => (string) $proposal['name'],
            'relation' => (string) $proposal['relation'],
            'date_of_birth' => $proposal['date_of_birth'] ?? null,
            'is_nominee' => $proposal['is_nominee'] ?? false,
        ], $actor, approved: true);
    }

    /** @param  array<string, mixed>  $proposal */
    private function applyJob(User $person, array $proposal, User $actor): void
    {
        $place = array_intersect_key($proposal, array_flip(Organisation::PLACE_FIELDS));
        $employment = array_intersect_key($proposal, array_flip(self::EMPLOYMENT_FIELDS));

        if (($employment['employee_no'] ?? null) !== null && EmployeeProfile::query()->where('employee_no', $employment['employee_no'])->where('user_id', '!=', $person->id)->exists()) {
            throw new LeaveDenied('Someone else now has that employee number. Decline the request instead.');
        }

        if ($employment !== []) {
            $this->employeeFiles->save($person, $employment, array_keys($employment), $actor);
        }

        if ($place !== []) {
            $this->organisation->place($person, $place, $actor, approved: true);
        }
    }

    /** Whether a proposed value is what the file already holds; a form sends numbers as text. */
    private static function same(mixed $value, mixed $now): bool
    {
        if ($value === null || $now === null) {
            return $value === $now;
        }

        return match (true) {
            $now instanceof \DateTimeInterface => (string) $value === $now->format('Y-m-d'),
            is_int($now), is_float($now) => (float) $value === (float) $now,
            default => (string) $value === (string) $now,
        };
    }

    /**
     * Who is told a request waits: the manager of someone in HR, otherwise HR, and administrators when nobody else
     * in HR is left to decide.
     *
     * @return Collection<int, User>
     */
    private function deciders(User $person): Collection
    {
        $manager = $this->managerFor($person);

        if ($manager !== null) {
            return collect([$manager]);
        }

        $others = $this->access->hrPeople(about: $person)->where('id', '!=', $person->id);

        return ($others->isNotEmpty() ? $others : $this->access->hrPeople(withAdministrators: true, about: $person)->where('id', '!=', $person->id))->values();
    }

    private function assertMayDecide(EmployeeChangeRequest $request, User $actor): void
    {
        $this->assertPending($request);
        $blocked = $this->blocked($request, $actor);

        if ($blocked !== null) {
            throw new LeaveDenied($blocked);
        }
    }

    private function assertPending(EmployeeChangeRequest $request): void
    {
        if (! $request->isPending()) {
            throw new LeaveDenied('This request is already '.lcfirst(EmployeeChangeRequest::STATUSES[$request->status] ?? $request->status).'.');
        }
    }

    private function tell(EmployeeChangeRequest $request, User $person, string $outcome, string $body): void
    {
        $person->notify(new HrNotice(
            HrNotice::CHANGE_DECIDED,
            'Your change to '.lcfirst(EmployeeChangeRequest::KINDS[$request->kind]).' is '.$outcome,
            $body,
            route('hr.people.file', $person),
        ));
    }
}
