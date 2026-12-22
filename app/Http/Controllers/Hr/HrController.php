<?php

namespace App\Http\Controllers\Hr;

use App\Documents\InvalidDocument;
use App\Hr\Access\PersonChoices;
use App\Hr\DocumentKind;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\HrOverview;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\OwnRecord;
use App\Http\Controllers\Controller;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\LeaveAdjustment;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The HR Centre page and the HR records behind it: employee files, staff documents and the leave allowances.
 * Everyone on staff opens the page for their own leave; the HR records need Manage HR and, for a person's records,
 * HR who look after that person. HR opens one person's records at a time (/hr?person=…).
 */
class HrController extends Controller
{
    public function __construct(
        private readonly EmployeeFiles $files,
        private readonly OwnRecord $ownRecord,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request, HrOverview $overview): View
    {
        $person = null;

        if ($request->filled('person') && $this->access->manages($request->user())) {
            $person = User::query()->findOrFail($request->integer('person'));
            abort_if($person->role?->isMachine(), 404);
            $this->access->authorizePerson($request->user(), $person);
        }

        return view('hr.index', $overview->for($request->user(), $person));
    }

    /** A person's own private phone and emergency contact. */
    public function saveOwn(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'personal_phone' => ['nullable', 'string', 'max:40'],
            'emergency_contact' => ['nullable', 'string', 'max:160'],
        ]);

        $this->files->save($request->user(), $input, EmployeeFiles::OWN_FIELDS, $request->user());

        if ($request->input('back') === 'welcome') {
            return redirect()->route('hr.welcome')->with('hr_status', 'Your contact details are saved.');
        }

        return $this->back('Your contact details are saved.', 'me');
    }

    public function saveFile(Request $request, User $member, PersonChoices $choices): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        if (! $this->ownRecord->mayKeep($request->user(), $member)) {
            return redirect()->to(route('hr.people.file', $member).'#change-requests')->with('hr_error', OwnRecord::REFUSED);
        }

        $profileId = EmployeeProfile::query()->where('user_id', $member->id)->value('id');
        $input = $request->validate([
            'employee_no' => ['nullable', 'string', 'max:20', Rule::unique('employee_profiles', 'employee_no')->ignore($profileId)],
            'joined_on' => ['nullable', 'date'],
            'probation_ends_on' => ['nullable', 'date'],
            'probation_outcome' => ['nullable', Rule::in(array_keys(EmployeeProfile::PROBATION_OUTCOMES))],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'nationality' => ['nullable', Rule::in(EmployeeProfile::nationalitiesFor($member->employeeProfile?->nationality))],
            'annual_leave_days' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'left_on' => ['nullable', 'date'],
            'exit_reason' => ['nullable', 'string', 'max:200'],
            'exit_type' => ['nullable', Rule::in(array_keys(EmployeeProfile::EXIT_TYPES))],
            'resigned_on' => ['nullable', 'date'],
            'rehire_eligible' => ['nullable', 'boolean'],
            'buddy_id' => ['nullable', 'integer', $choices->colleague($member->id)],
            'personal_phone' => ['nullable', 'string', 'max:40'],
            'emergency_contact' => ['nullable', 'string', 'max:160'],
        ]);

        $this->files->save($member, $input, [...EmployeeFiles::HR_FIELDS, ...EmployeeFiles::OWN_FIELDS], $request->user());

        if ($request->input('back') === 'file') {
            return redirect()->to(route('hr.people.file', $member).'#employment')->with('hr_status', $member->name.'\'s employment details are saved.');
        }

        return $this->toPerson($member->id, $member->name.'\'s employee file is saved.');
    }

    public function storeDocument(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        if (! $this->ownRecord->mayKeep($request->user(), $member)) {
            return redirect()->to(route('hr.people.file', $member).'#change-requests')->with('hr_error', OwnRecord::REFUSED);
        }

        $input = $request->validate([
            'kind' => ['required', Rule::enum(DocumentKind::class)],
            'number' => ['nullable', 'string', 'max:60'],
            'expires_on' => ['nullable', 'date'],
            'scan' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)],
        ]);

        try {
            $document = $this->files->saveDocument($member, $input, $request->user(), $request->file('scan'));
        } catch (InvalidDocument $invalid) {
            return redirect()->to($request->input('back') === 'file' ? route('hr.people.file', $member).'#documents' : $this->personUrl($member->id))->with('hr_error', 'The scan was not kept: '.$invalid->getMessage());
        }

        $message = $member->name.'\'s '.lcfirst($document->kind->label()).' is saved.';

        return $request->input('back') === 'file'
            ? redirect()->to(route('hr.people.file', $member).'#documents')->with('hr_status', $message)
            : $this->toPerson($member->id, $message);
    }

    public function destroyDocument(Request $request, EmployeeDocument $employeeDocument): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->authorizeUserId($request, $employeeDocument->user_id);

        if (! $this->ownRecord->mayKeep($request->user(), $employeeDocument->user_id)) {
            return redirect()->to(route('hr.people.file', $employeeDocument->user_id).'#change-requests')->with('hr_error', OwnRecord::REFUSED);
        }

        $this->files->removeDocument($employeeDocument, $request->user());

        return $request->input('back') === 'file'
            ? redirect()->to(route('hr.people.file', $employeeDocument->user_id).'#documents')->with('hr_status', 'The document is removed.')
            : $this->toPerson($employeeDocument->user_id, 'The document is removed.');
    }

    /** The general allowances apply to everyone: HR for the whole group only. A person's own figure is on their file. */
    public function saveAllowances(Request $request, LeaveDesk $leave): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'annual' => ['required', 'numeric', 'min:0', 'max:99'],
            'sick' => ['required', 'numeric', 'min:0', 'max:99'],
            'accrual' => ['nullable', 'boolean'],
            'carry_max' => ['nullable', 'numeric', 'min:0', 'max:99'],
        ]);

        $leave->saveAllowances(
            (float) $input['annual'],
            (float) $input['sick'],
            $request->user(),
            $request->has('policy') ? (bool) ($input['accrual'] ?? false) : null,
            $request->has('policy') ? (float) ($input['carry_max'] ?? 0) : null,
        );

        return redirect()->to(route('hr.leave-rules.index').'#allowances')->with('hr_status', 'The leave allowances are saved.');
    }

    /** Days added to, or taken off, a person's annual leave for a year. */
    public function storeAdjustment(Request $request, User $member, LeaveDesk $leave): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        $input = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'days' => ['required', 'numeric', 'min:-99', 'max:99', 'not_in:0'],
            'note' => ['required', 'string', 'max:200'],
        ], ['note.required' => 'Say what the adjustment is for.']);

        if (! $this->ownRecord->mayKeep($request->user(), $member)) {
            return redirect()->to($this->personUrl($member->id))->with('hr_error', 'Someone else in HR, or an administrator, adjusts your own leave balance.');
        }

        $leave->adjust($member, (int) $input['year'], (float) $input['days'], $input['note'], $request->user());

        return $this->toPerson($member->id, $member->name.'\'s annual leave for '.$input['year'].' is adjusted by '.LeaveDesk::days((float) $input['days']).'.');
    }

    public function destroyAdjustment(Request $request, LeaveAdjustment $leaveAdjustment, LeaveDesk $leave): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->authorizeUserId($request, $leaveAdjustment->user_id);

        if (! $this->ownRecord->mayKeep($request->user(), $leaveAdjustment->user_id)) {
            return redirect()->to($this->personUrl($leaveAdjustment->user_id))->with('hr_error', 'Someone else in HR, or an administrator, adjusts your own leave balance.');
        }

        $leave->removeAdjustment($leaveAdjustment, $request->user());

        return $this->toPerson($leaveAdjustment->user_id, 'The adjustment is removed.');
    }

    /** Carries everyone's unused annual leave from last year into this one, up to the limit. HR for the whole group only. */
    public function carryForward(Request $request, LeaveDesk $leave): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());
        $year = LeaveDesk::today()->year;

        try {
            $people = $leave->carryForward($year, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.leave-rules.index').'#allowances')->with('hr_error', $denied->getMessage());
        }

        return $this->back($people === 0
            ? 'Nothing to carry forward: nobody has unused '.($year - 1).' leave that was not already carried.'
            : ($leave->rules()['carry_needs_approval']
                ? 'Unused '.($year - 1).' leave for '.$people.' '.($people === 1 ? 'person' : 'people').' is waiting for approval below. It counts once approved.'
                : 'Unused '.($year - 1).' leave carried into '.$year.' for '.$people.' '.($people === 1 ? 'person' : 'people').'.'), 'allowances', route('hr.leave-rules.index'));
    }

    private function back(string $message, string $anchor, ?string $page = null): RedirectResponse
    {
        return redirect()->to(($page ?? route('hr.index')).'#'.$anchor)->with('hr_status', $message);
    }

    /** Back to the one person's records on HR Centre. */
    private function toPerson(int $userId, string $message): RedirectResponse
    {
        return redirect()->to($this->personUrl($userId))->with('hr_status', $message);
    }

    private function personUrl(int $userId): string
    {
        return route('hr.index', ['person' => $userId]).'#person-'.$userId;
    }

    /** A record that belongs to a person (a document, an adjustment) is reached only by HR who look after them. */
    private function authorizeUserId(Request $request, int $userId): void
    {
        $person = User::query()->find($userId);
        abort_if($person === null, 404);
        $this->access->authorizePerson($request->user(), $person);
    }
}
