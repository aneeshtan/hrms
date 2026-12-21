<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\CompanyFilter;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\Shifts\Rosters;
use App\Hr\Shifts\ShiftFor;
use App\Hr\Shifts\Shifts;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrCompany;
use App\Models\HrRosterPattern;
use App\Models\HrShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The roster, a part of the Attendance page: the people whose roster the viewer sets (HR's people, a manager's direct
 * reports) by the days of one week, fifty people a page, filtered by company, department and name. Each day takes a
 * shift, "off", or follows the person's weekly pattern; a weekly pattern can be set from a date; last week's days can
 * be copied. Changes are drafts until published. HR who look after a company also keep its shifts here.
 */
class RosterController extends Controller
{
    public function __construct(
        private readonly Rosters $rosters,
        private readonly Shifts $shifts,
        private readonly ShiftFor $shiftFor,
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
        private readonly CompanyFilter $companyFilter,
        private readonly LeaveCalendar $calendar,
    ) {}

    public function index(Request $request): View
    {
        $viewer = $request->user();
        abort_unless($this->rosters->setsAny($viewer), 403);

        $week = $this->week($request->query('week'), app(LeaveDesk::class)->todayFor($viewer));
        $managesHr = $this->access->manages($viewer);
        $companyFilter = $managesHr
            ? $this->companyFilter->resolve($viewer, $request->query('company'))
            : ['options' => collect(), 'selected' => null];
        $filters = [
            'company' => $companyFilter['selected'],
            'department' => (int) $request->query('department') ?: null,
            'q' => mb_substr(trim((string) $request->query('q')), 0, 100) ?: null,
        ];
        $page = $this->filtered($viewer, $filters)
            ->with(['employeeProfile.company:id,name,parent_id', 'department:id,name'])
            ->orderBy('name')->orderBy('id')
            ->paginate(Rosters::PER_PAGE, ['*'], 'page')
            ->withQueryString();
        $people = $page->getCollection();
        $dates = collect(range(0, 6))->map(fn (int $offset): CarbonImmutable => $week->addDays($offset));
        $rows = $this->rosters->days($people->pluck('id')->all(), $week, $week->addDays(6));
        $effective = $this->shiftFor->forPeople($people, $week, $week->addDays(6));
        $companyIds = $people->map(fn (User $person): array => array_filter([$person->employeeProfile?->company_id, $person->employeeProfile?->company?->parent_id]))->flatten()->unique()->values()->all();
        $shiftsByCompany = $this->shiftFor->shiftsOf($companyIds);
        $pendingPatterns = HrRosterPattern::query()->whereIn('user_id', $people->pluck('id'))->whereNull('published_at')->get()->groupBy('user_id');
        $daysOff = $people->mapWithKeys(fn (User $person): array => [$person->id => $this->calendar->daysOff($person, $week, $week->addDays(6))])->all();
        $shiftCompanies = $managesHr ? $this->scopes->companiesFor($viewer) : collect();

        return view('hr.attendance.roster', [
            'week' => $week,
            'dates' => $dates,
            'filters' => $filters,
            'people' => $people,
            'peoplePage' => $page,
            'rows' => $rows,
            'effective' => $effective,
            'daysOff' => $daysOff,
            'shiftsByCompany' => $shiftsByCompany,
            'pendingPatterns' => $pendingPatterns,
            'waiting' => $this->rosters->waiting($this->filtered($viewer, $filters)),
            'companies' => $companyFilter['options'],
            'departments' => Department::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'managesHr' => $managesHr,
            'shiftCompanies' => $shiftCompanies,
            'allShifts' => $managesHr ? HrShift::query()->whereIn('company_id', $shiftCompanies->pluck('id'))->with('company:id,name')->orderBy('company_id')->orderBy('starts_at')->get() : collect(),
        ]);
    }

    /** Saves the week's days as drafts. */
    public function saveDays(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'cells' => ['required', 'array', 'max:'.Rosters::PER_PAGE],
            'cells.*' => ['array', 'max:7'],
            'cells.*.*' => ['nullable', 'string', 'max:12'],
        ]);

        try {
            $changed = $this->rosters->setDays($request->user(), $input['cells']);
        } catch (LeaveDenied $denied) {
            abort_if(str_starts_with($denied->getMessage(), 'You set the roster only'), 403);

            return $this->back($request)->with('hr_error', $denied->getMessage());
        }

        return $this->back($request)->with('hr_status', $changed === 0 ? 'Nothing changed.' : $changed.' '.($changed === 1 ? 'day is' : 'days are').' saved as a draft. Publish the roster for them to count.');
    }

    public function savePattern(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'week' => ['required', 'array'],
            'week.*' => ['nullable', 'string', 'max:12'],
        ]);
        $person = User::query()->with('employeeProfile')->findOrFail((int) $input['user_id']);
        abort_unless($this->rosters->canSet($request->user(), $person), 403);

        try {
            $this->rosters->setPattern($request->user(), $person, CarbonImmutable::parse($input['starts_on'], 'UTC'), $input['week']);
        } catch (LeaveDenied $denied) {
            return $this->back($request)->with('hr_error', $denied->getMessage());
        }

        return $this->back($request)->with('hr_status', $person->name.'\'s weekly pattern from '.CarbonImmutable::parse($input['starts_on'])->format('j M Y').' is saved as a draft.');
    }

    public function copyWeek(Request $request): RedirectResponse
    {
        $viewer = $request->user();
        abort_unless($this->rosters->setsAny($viewer), 403);
        $week = $this->week($request->input('week'), app(LeaveDesk::class)->todayFor($viewer));
        $people = $this->filtered($viewer, $this->filtersFrom($request))->with('employeeProfile')->limit(2000)->get();
        $copied = $this->rosters->copyWeek($viewer, $people, $week);

        return $this->back($request)->with('hr_status', $copied === 0 ? 'Last week has no days set by hand to copy.' : $copied.' '.($copied === 1 ? 'day is' : 'days are').' copied from last week as a draft.');
    }

    public function publish(Request $request): RedirectResponse
    {
        $viewer = $request->user();
        abort_unless($this->rosters->setsAny($viewer), 403);
        $told = $this->rosters->publish($viewer, $this->filtered($viewer, $this->filtersFrom($request)));

        return $this->back($request)->with('hr_status', $told === 0 ? 'There was nothing to publish.' : 'The roster is published. '.$told.' '.($told === 1 ? 'person is' : 'people are').' told.');
    }

    public function storeShift(Request $request): RedirectResponse
    {
        return $this->saveShift($request, null);
    }

    public function updateShift(Request $request, HrShift $shift): RedirectResponse
    {
        return $this->saveShift($request, $shift);
    }

    private function saveShift(Request $request, ?HrShift $shift): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'company_id' => [$shift === null ? 'required' : 'nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'name' => ['required', 'string', 'max:60'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
            'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:180'],
            'colour' => ['nullable', Rule::in(array_keys(HrShift::COLOURS))],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $company = HrCompany::query()->findOrFail($shift?->company_id ?? (int) $input['company_id']);
        $input['is_active'] = $shift === null ? true : $request->boolean('is_active');

        try {
            $saved = $this->shifts->save($company, $input, $request->user(), $shift);
        } catch (LeaveDenied $denied) {
            return $this->back($request, 'shifts')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back($request, 'shifts')->with('hr_status', 'The shift '.$saved->name.' of '.$company->name.' is saved.');
    }

    /**
     * The people whose roster the viewer sets, narrowed by the filters.
     *
     * @param  array{company: int|null, department: int|null, q: string|null}  $filters
     * @return Builder<User>
     */
    private function filtered(User $viewer, array $filters): Builder
    {
        return $this->rosters->scope($viewer, User::query())
            ->when($filters['company'] !== null, fn ($query) => $this->companyFilter->constrain($query, $filters['company']))
            ->when($filters['department'] !== null, fn ($query) => $query->where('department_id', $filters['department']))
            ->when($filters['q'] !== null, fn ($query) => $query->where('name', 'like', '%'.addcslashes((string) $filters['q'], '%_\\').'%'));
    }

    /** @return array{company: int|null, department: int|null, q: string|null} */
    private function filtersFrom(Request $request): array
    {
        return [
            'company' => (int) $request->input('company') ?: null,
            'department' => (int) $request->input('department') ?: null,
            'q' => mb_substr(trim((string) $request->input('q')), 0, 100) ?: null,
        ];
    }

    private function week(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? CarbonImmutable::parse($value, 'UTC')
            : CarbonImmutable::parse($today->toDateString(), 'UTC');

        return $date->startOfWeek(CarbonImmutable::MONDAY);
    }

    private function back(Request $request, string $anchor = 'roster'): RedirectResponse
    {
        return redirect()->to(route('hr.attendance.roster', array_filter([
            'week' => $request->input('week'),
            'company' => $request->input('company'),
            'department' => $request->input('department'),
            'q' => $request->input('q'),
            'page' => $request->input('page'),
        ])).'#'.$anchor);
    }
}
