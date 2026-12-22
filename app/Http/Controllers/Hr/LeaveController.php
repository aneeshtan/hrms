<?php

namespace App\Http\Controllers\Hr;

use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveStatus;
use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Asking for leave, deciding a request and cancelling one. Who may do each, and which kinds of leave a person may ask
 * for, is decided in App\Hr\LeaveDesk.
 */
class LeaveController extends Controller
{
    public function __construct(private readonly LeaveDesk $leave) {}

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'type' => ['required', 'string', 'max:20', 'regex:/^[a-z0-9_]+$/'],
            'starts_on' => ['required', 'date', 'after:-1 year', 'before:+2 years'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on', 'before:+2 years'],
            'half_day' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'replacement_id' => ['nullable', 'integer'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)],
        ], ['type.regex' => 'Choose a kind of leave from the list.']);

        return $this->attempt(function () use ($request, $input): string {
            $leave = $this->leave->request($request->user(), $input, $request->file('attachment'));

            return 'Your request for '.LeaveDesk::days($leave->days).' is sent for approval.';
        }, 'me');
    }

    /**
     * HR asks for someone who cannot ask themselves, in an emergency: one of the active staff they look after, never
     * themselves. Their manager decides it.
     */
    public function storeOnBehalf(Request $request, HrAccess $access): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $scope = $access->managed($actor);
        $input = $request->validate([
            'behalf.user_id' => ['required', 'integer', Rule::exists('users', 'id')->where(fn ($staff) => $scope->constrainUsers(
                $staff->where('is_active', true)
                    ->where('id', '!=', $actor->id)
                    ->where(fn ($people) => $people->whereNull('role')->orWhere('role', '!=', Role::MachineService->value)),
                'users.id',
            ))],
            'behalf.type' => ['required', 'string', 'max:20', 'regex:/^[a-z0-9_]+$/'],
            'behalf.starts_on' => ['required', 'date', 'after:-1 year', 'before:+2 years'],
            'behalf.ends_on' => ['required', 'date', 'after_or_equal:behalf.starts_on', 'before:+2 years'],
            'behalf.half_day' => ['nullable', 'boolean'],
            'behalf.reason' => ['required', 'string', 'max:500'],
            'behalf.replacement_id' => ['nullable', 'integer'],
            'behalf.attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)],
        ], [
            'behalf.user_id.exists' => 'Choose an employee you look after from the list. Ask for your own leave under My leave.',
            'behalf.type.regex' => 'Choose a kind of leave from the list.',
            'behalf.ends_on.after_or_equal' => 'The last day cannot be before the first day.',
            'behalf.reason.required' => 'Say what happened, so the manager can decide.',
        ], [
            'behalf.user_id' => 'employee', 'behalf.type' => 'kind of leave', 'behalf.starts_on' => 'first day', 'behalf.ends_on' => 'last day',
            'behalf.reason' => 'reason', 'behalf.attachment' => 'supporting document',
        ])['behalf'];

        return $this->attempt(function () use ($request, $input): string {
            $person = User::query()->findOrFail((int) $input['user_id']);
            $leave = $this->leave->request($person, $input, $request->file('behalf.attachment'), $request->user());

            return 'Leave of '.LeaveDesk::days($leave->days).' for '.$person->name.' is sent to '.$this->leave->behalfDeciders($person, $request->user())->pluck('name')->join(', ', ' or ').' for approval.';
        }, 'on-behalf');
    }

    public function decide(Request $request, LeaveRequest $leave): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'decline'])],
            'note' => ['nullable', 'string', 'max:300', 'required_if:decision,decline'],
        ], ['note.required_if' => 'Say why the leave is declined.']);

        return $this->attempt(function () use ($request, $leave, $input): string {
            $decided = $this->leave->decide($leave, $request->user(), $input['decision'] === 'approve', $input['note'] ?? null);

            if ($decided->status === LeaveStatus::Pending) {
                return 'Approved at your step. It goes to the next approver, and '.$leave->user?->name.' is told once it is decided.';
            }

            return 'The leave is '.($input['decision'] === 'approve' ? 'approved' : 'declined').' and '.$leave->user?->name.' is told.';
        }, 'decide');
    }

    public function cancel(Request $request, LeaveRequest $leave): RedirectResponse
    {
        return $this->attempt(function () use ($request, $leave): string {
            $this->leave->cancel($leave, $request->user());

            return 'The leave is cancelled.';
        }, $request->input('from') === 'on-behalf' ? 'on-behalf' : 'me');
    }

    /** @param  callable(): string  $action */
    private function attempt(callable $action, string $anchor): RedirectResponse
    {
        $to = redirect()->to(route('hr.index').'#'.$anchor);

        try {
            return $to->with('hr_status', $action());
        } catch (LeaveDenied $denied) {
            return $to->with('hr_error', $denied->getMessage())->withInput();
        }
    }
}
