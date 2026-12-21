<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\Checklists;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\CompOff;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\LeaveRules\LeaveEncashments;
use App\Hr\LeaveRules\LeaveTypes;
use App\Hr\LeaveRules\RulesAccess;
use App\Hr\LeaveType;
use App\Hr\Org\Organisation;
use App\Hr\Payroll\PayAccess;
use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\HrCompOffCredit;
use App\Models\HrHoliday;
use App\Models\HrLeaveType;
use App\Models\LeaveAdjustment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Leave rules page (kinds of leave and public holidays by country, the leave switches, carried-forward leave
 * waiting for approval), which needs Manage HR, and comp-off credit, which everyone on staff asks for and a manager
 * or HR decides. HR scoped to a country or company read the rules for everyone and those where they work, and change
 * only the rules of a country or company they look after in full (App\Hr\LeaveRules\RulesAccess).
 */
class LeaveRulesController extends Controller
{
    public function __construct(
        private readonly LeaveDesk $leave,
        private readonly LeaveTypes $types,
        private readonly LeaveCalendar $calendar,
        private readonly CompOff $compOff,
        private readonly RulesAccess $rulesAccess,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request, Organisation $organisation, HrScopes $scopes): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $group = $this->access->managesGroup($actor);
        $this->types->forget();
        $countries = collect($this->rulesAccess->countriesSeen($actor));

        return view('hr.leave-rules.index', [
            'today' => LeaveDesk::today(),
            'types' => $this->rulesAccess->typesSeen($actor, $this->types->all()),
            'general' => $this->types->general(),
            'allowances' => $this->leave->allowances(),
            'changing' => LeaveType::tryFrom((string) $request->string('change')),
            'holidays' => $this->rulesAccess->holidaysSeen($actor, $this->calendar->listing()),
            'companies' => $group ? $organisation->companies()->values() : $scopes->companiesFor($actor)->filter(fn ($company): bool => $this->rulesAccess->managesWholeCompany($actor, $company->id))->values(),
            'countries' => $countries,
            'ownCountries' => $countries->filter(fn (string $country): bool => $this->rulesAccess->managesCountry($actor, $country))->values(),
            'managesGroup' => $group,
            'canChange' => fn (HrLeaveType $type): bool => $this->rulesAccess->canChangeType($actor, $type),
            'ownsCountry' => fn (string $country): bool => $this->rulesAccess->managesCountry($actor, $country),
            'rules' => $this->leave->rules(),
            'policy' => $this->leave->policy(),
            'templates' => app(Checklists::class)->templates(),
            'compOffWaiting' => $this->compOff->waitingFor($actor),
            'carryWaiting' => $this->leave->carryWaiting($actor),
            'encashments' => app(LeaveEncashments::class)->listFor($actor),
            'payCompanies' => app(PayAccess::class)->companies($actor),
            'encashmentRules' => app(LeaveEncashments::class),
        ]);
    }

    public function storeType(Request $request): RedirectResponse
    {
        return $this->saveType($request, null);
    }

    public function updateType(Request $request, HrLeaveType $hrLeaveType): RedirectResponse
    {
        return $this->saveType($request, $hrLeaveType);
    }

    /** Holidays pasted for a country, one per line. */
    public function storeHolidays(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'country' => ['required', 'string', 'alpha', 'size:2'],
            'holidays' => ['required', 'string', 'max:10000'],
        ], ['country.size' => 'Write the country as its two-letter code, for example AE, IN or SA.']);

        return $this->attempt(function () use ($request, $input): string {
            $read = $this->calendar->paste($input['country'], $input['holidays'], $request->user());

            return $read.' '.($read === 1 ? 'holiday is' : 'holidays are').' saved for '.strtoupper($input['country']).'. New ones are drafts: confirm the year for them to count.';
        }, 'holidays');
    }

    public function confirmHolidays(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'country' => ['required', 'string', 'alpha', 'size:2'],
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
        ]);

        $confirmed = $this->calendar->confirmYear($input['country'], (int) $input['year'], $request->user());

        return $this->back('holidays')->with('hr_status', $confirmed === 0
            ? 'There were no draft holidays to confirm for '.strtoupper($input['country']).' in '.$input['year'].'.'
            : $confirmed.' '.($confirmed === 1 ? 'holiday' : 'holidays').' confirmed for '.strtoupper($input['country']).' in '.$input['year'].'. Leave asked for from now on leaves them out.');
    }

    public function destroyHoliday(Request $request, HrHoliday $hrHoliday): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->calendar->remove($hrHoliday, $request->user());

        return $this->back('holidays')->with('hr_status', 'The holiday is removed.');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'refuse_beyond_balance' => ['nullable', 'boolean'],
            'carry_needs_approval' => ['nullable', 'boolean'],
        ]);

        $this->leave->saveRules((bool) ($input['refuse_beyond_balance'] ?? false), (bool) ($input['carry_needs_approval'] ?? false), $request->user());

        return $this->back('settings')->with('hr_status', 'The leave settings are saved.');
    }

    /** A person asks for comp-off credit for a weekend day or public holiday they work. */
    public function storeCompOff(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'worked_on' => ['required', 'date', 'after:-4 months', 'before:+3 months'],
            'half_day' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'max:300'],
        ], [
            'reason.required' => 'Say what the work on that day is for.',
            'worked_on.before' => 'Ask for credit at most three months ahead.',
            'worked_on.after' => 'That day is too long ago: comp-off credit lasts three months.',
        ]);

        $to = redirect()->to(route('hr.index').'#comp-off');

        try {
            $credit = $this->compOff->request($request->user(), $input, $this->leave->deciders($request->user()));
        } catch (LeaveDenied $denied) {
            return $to->with('hr_error', $denied->getMessage())->withInput();
        }

        return $to->with('hr_status', 'Your request for '.LeaveDesk::days($credit->days).' of comp-off credit is sent for approval.');
    }

    public function decideCompOff(Request $request, HrCompOffCredit $hrCompOffCredit): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'decline'])],
            'note' => ['nullable', 'string', 'max:300', 'required_if:decision,decline'],
            'from' => ['nullable', Rule::in(['rules'])],
        ], ['note.required_if' => 'Say why the credit is declined.']);

        $to = ($input['from'] ?? null) === 'rules' ? $this->back('comp-off') : redirect()->to(route('hr.index').'#comp-off-decide');
        $hrCompOffCredit->loadMissing('user');

        try {
            $this->compOff->decide($hrCompOffCredit, $request->user(), $input['decision'] === 'approve', $input['note'] ?? null);
        } catch (LeaveDenied $denied) {
            return $to->with('hr_error', $denied->getMessage());
        }

        return $to->with('hr_status', 'The comp-off credit is '.($input['decision'] === 'approve' ? 'approved' : 'declined').' and '.$hrCompOffCredit->user?->name.' is told.');
    }

    public function decideCarry(Request $request, LeaveAdjustment $leaveAdjustment): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['decision' => ['required', Rule::in(['approve', 'decline'])]]);
        $leaveAdjustment->loadMissing('user');
        if ($leaveAdjustment->user === null) {
            $this->access->authorizeGroup($request->user());
        } else {
            $this->access->authorizePerson($request->user(), $leaveAdjustment->user);
        }

        return $this->attempt(function () use ($request, $leaveAdjustment, $input): string {
            $this->leave->decideCarry($leaveAdjustment, $request->user(), $input['decision'] === 'approve');

            return $leaveAdjustment->user?->name.'\'s carried-forward leave is '.($input['decision'] === 'approve' ? 'approved and added to their balance.' : 'declined.');
        }, 'carry');
    }

    public function decideAllCarry(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['decision' => ['required', Rule::in(['approve', 'decline'])]]);
        $decided = $this->leave->decideAllCarry($request->user(), $input['decision'] === 'approve');

        return $this->back('carry')->with('hr_status', $decided === 0
            ? 'Nothing was waiting that you can decide. Someone else in HR decides your own carried-forward leave.'
            : 'Carried-forward leave '.($input['decision'] === 'approve' ? 'approved' : 'declined').' for '.$decided.' '.($decided === 1 ? 'person' : 'people').'.');
    }

    private function saveType(Request $request, ?HrLeaveType $type): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'key' => [$type === null ? 'required' : 'nullable', 'string', 'max:20', 'regex:/^[a-z][a-z0-9_]*$/'],
            'label' => ['required', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'alpha', 'size:2'],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'counting' => ['required', Rule::in(array_keys(HrLeaveType::COUNTING))],
            'allowance_days' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'paid' => ['required', Rule::in(array_keys(HrLeaveType::PAID))],
            'needs_balance' => ['nullable', 'boolean'],
            'gender' => ['nullable', Rule::in(array_keys(EmployeeProfile::GENDERS))],
            'min_service_months' => ['nullable', 'integer', 'min:0', 'max:600'],
            'max_days' => ['nullable', 'numeric', 'min:0.5', 'max:999'],
            'needs_attachment' => ['nullable', 'boolean'],
            'attachment_over_days' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'half_day_allowed' => ['nullable', 'boolean'],
            'status' => ['required', Rule::in(array_keys(HrLeaveType::STATUSES))],
            'is_active' => ['nullable', 'boolean'],
            'encashable' => ['nullable', 'boolean'],
            'encash_max_days' => ['nullable', 'numeric', 'min:0.5', 'max:999'],
        ], [
            'key.regex' => 'Write the key in small letters, digits and underscores, starting with a letter: for example paternity or hajj_leave.',
            'country.size' => 'Write the country as its two-letter code, for example AE, IN or SA.',
        ]);

        if ($type !== null) {
            unset($input['key']);
        }

        foreach (['needs_balance', 'needs_attachment', 'half_day_allowed', 'is_active', 'encashable'] as $switch) {
            $input[$switch] = (bool) ($input[$switch] ?? false);
        }

        foreach (['country', 'company_id', 'allowance_days', 'gender', 'min_service_months', 'max_days', 'attachment_over_days', 'encash_max_days'] as $optional) {
            $input[$optional] ??= null;
        }

        return $this->attempt(function () use ($request, $type, $input): string {
            $saved = $this->types->save($type, $input, $request->user());

            return $saved->label.' is saved'.($saved->isConfirmed() ? ($saved->is_active ? ' and offered to the people it covers.' : ', but it is not active, so nobody is offered it.') : ' as a draft. Confirm it for staff to be offered it.');
        }, 'types');
    }

    /** @param  callable(): string  $action */
    private function attempt(callable $action, string $anchor): RedirectResponse
    {
        try {
            return $this->back($anchor)->with('hr_status', $action());
        } catch (LeaveDenied $denied) {
            return $this->back($anchor)->with('hr_error', $denied->getMessage())->withInput();
        }
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.leave-rules.index').'#'.$anchor);
    }
}
