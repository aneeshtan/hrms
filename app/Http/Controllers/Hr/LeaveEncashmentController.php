<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveRules\LeaveEncashments;
use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrLeaveEncashment;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Leave paid out, on the Leave rules page: HR with access to pay record it for a person by their employee number or
 * email, someone else approves or declines it, and HR set the days a company divides the monthly basic by.
 */
class LeaveEncashmentController extends Controller
{
    public function __construct(private readonly LeaveEncashments $encashments) {}

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'person' => ['required', 'string', 'max:120'],
            'leave_type' => ['required', 'string', 'max:20'],
            'days' => ['required', 'numeric', 'min:0.5', 'max:365'],
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'note' => ['nullable', 'string', 'max:200'],
        ], ['person.required' => 'Give the person\'s employee number or email.']);

        $person = $this->find($input['person']);

        if ($person === null || ! $this->encashments->mayRecord($request->user(), $person)) {
            return $this->back()->with('hr_error', 'Nobody you record pay for has that employee number or email.')->withInput();
        }

        try {
            $this->encashments->record($person, $input['leave_type'], (float) $input['days'], (int) $input['year'], $input['note'] ?? null, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back()->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back()->with('hr_status', 'Leave paid out for '.$person->name.' is recorded. Someone else in HR approves it.');
    }

    public function decide(Request $request, HrLeaveEncashment $encashment): RedirectResponse
    {
        $input = $request->validate(['decision' => ['required', Rule::in(['approve', 'decline'])]]);

        try {
            $this->encashments->decide($encashment, $request->user(), $input['decision'] === 'approve');
        } catch (LeaveDenied $denied) {
            return $this->back()->with('hr_error', $denied->getMessage());
        }

        return $this->back()->with('hr_status', 'The encashment is '.($input['decision'] === 'approve' ? 'approved: the days come off the balance and are paid with the next pay run.' : 'declined.'));
    }

    public function saveDivisor(Request $request, HrCompany $company): RedirectResponse
    {
        $input = $request->validate(['divisor' => ['nullable', 'integer', 'min:20', 'max:31']]);

        try {
            $this->encashments->saveDivisor($company, isset($input['divisor']) ? (int) $input['divisor'] : null, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back()->with('hr_error', $denied->getMessage());
        }

        return $this->back()->with('hr_status', 'The daily rate of '.$company->name.' is the monthly basic ÷ '.($input['divisor'] ?? LeaveEncashments::DEFAULT_DIVISOR).'.');
    }

    private function find(string $who): ?User
    {
        $who = trim($who);
        $byNumber = EmployeeProfile::query()->whereRaw('upper(employee_no) = ?', [mb_strtoupper($who)])->value('user_id');

        return Departments::staff(User::query())
            ->where(fn ($query) => $query->where('id', $byNumber ?? 0)->orWhereRaw('lower(email) = ?', [mb_strtolower($who)]))
            ->with('employeeProfile')
            ->first();
    }

    private function back(): RedirectResponse
    {
        return redirect()->to(route('hr.leave-rules.index').'#encashments');
    }
}
