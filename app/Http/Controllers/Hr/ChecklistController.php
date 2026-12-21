<?php

namespace App\Http\Controllers\Hr;

use App\Hr\ChecklistKind;
use App\Hr\Checklists;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Http\Controllers\Controller;
use App\Models\EmployeeTask;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Onboarding and exit checklists. HR for the person starts, extends and hands out the steps; the owner of a step, or
 * HR for the person, ticks it off. The templates are group-wide settings.
 */
class ChecklistController extends Controller
{
    public function __construct(
        private readonly Checklists $checklists,
        private readonly HrAccess $access,
    ) {}

    public function start(Request $request, User $member, string $kind): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        try {
            $steps = $this->checklists->start($member, ChecklistKind::from($kind), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('people')->with('hr_error', $denied->getMessage());
        }

        return $this->back('person-'.$member->id)->with('hr_status', ChecklistKind::from($kind)->label().' checklist started for '.$member->name.': '.$steps.' steps.');
    }

    public function store(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        $input = $request->validate([
            'kind' => ['required', Rule::enum(ChecklistKind::class)],
            'title' => ['required', 'string', 'max:200'],
            'assignee_id' => ['nullable', 'integer'],
        ]);

        $this->checklists->add($member, ChecklistKind::from($input['kind']), $input['title'], $this->staff($input['assignee_id'] ?? null), $request->user());

        return $this->back('person-'.$member->id)->with('hr_status', 'The step is added.');
    }

    /** Tick a step off, reopen it, or hand it to someone else. */
    public function update(Request $request, EmployeeTask $employeeTask): RedirectResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['done', 'reopen', 'assign'])],
            'assignee_id' => ['nullable', 'integer'],
        ]);

        if ($input['action'] === 'assign') {
            Gate::authorize(HrAccess::PERMISSION);
            $this->authorizeTaskPerson($request, $employeeTask);
            $this->checklists->assign($employeeTask, $this->staff($input['assignee_id'] ?? null), $request->user());

            return $this->back('person-'.$employeeTask->user_id)->with('hr_status', 'The step has a new owner.');
        }

        $anchor = $employeeTask->user !== null && app(HrAccess::class)->managesPerson($request->user(), $employeeTask->user) && $request->input('from') !== 'tasks' ? 'person-'.$employeeTask->user_id : 'tasks';

        try {
            $this->checklists->setDone($employeeTask, $input['action'] === 'done', $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back($anchor)->with('hr_error', $denied->getMessage());
        }

        return $this->back($anchor)->with('hr_status', $input['action'] === 'done' ? 'Done: '.$employeeTask->title : 'Reopened: '.$employeeTask->title);
    }

    public function destroy(Request $request, EmployeeTask $employeeTask): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->authorizeTaskPerson($request, $employeeTask);
        $employeeTask->delete();

        return $this->back('person-'.$employeeTask->user_id)->with('hr_status', 'The step is removed.');
    }

    public function saveTemplates(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'onboarding' => ['nullable', 'string', 'max:8000'],
            'offboarding' => ['nullable', 'string', 'max:8000'],
        ]);

        $this->checklists->saveTemplates((string) ($input['onboarding'] ?? ''), (string) ($input['offboarding'] ?? ''), $request->user());

        return redirect()->to(route('hr.leave-rules.index').'#checklists')->with('hr_status', 'The checklists are saved. They apply to checklists started from now on.');
    }

    /** HR for the person the step's checklist is about. */
    private function authorizeTaskPerson(Request $request, EmployeeTask $task): void
    {
        $person = $task->user;
        abort_if($person === null, 404);
        $this->access->authorizePerson($request->user(), $person);
    }

    /** An active member of staff by id, or null for "HR". */
    private function staff(int|string|null $id): ?User
    {
        return $id === null || $id === '' ? null : Departments::staff(User::query())->findOrFail((int) $id);
    }

    /** Back to HR Centre: to the one person's file when the anchor names a person, else to that section. */
    private function back(string $anchor): RedirectResponse
    {
        $personId = str_starts_with($anchor, 'person-') ? (int) substr($anchor, 7) : null;

        return redirect()->to(route('hr.index', $personId ? ['person' => $personId] : []).'#'.$anchor);
    }
}
