<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Organisation;
use App\Hr\Org\Positions;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrPosition;
use App\Models\HrRequisition;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Positions tab of Organisation: budget against people filling the seats by company and department, the list of
 * positions with who fills each one and its vacancies, and the forms to add or change one. A person is put in a
 * position from their staff file. All of it needs Manage HR; each HR person sees and keeps their own companies.
 */
class PositionController extends Controller
{
    public function __construct(
        private readonly Positions $positions,
        private readonly Organisation $organisation,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $companies = $this->organisation->companiesFor($actor);
        $companyId = $companies->has($request->integer('company')) ? $request->integer('company') : null;
        $status = array_key_exists((string) $request->query('status'), HrPosition::SHOWN_STATUSES) ? (string) $request->query('status') : null;

        $list = $this->positions->query($actor)
            ->with(['company:id,name', 'department:id,name', 'grade:id,code,name', 'reportsTo:id,title'])
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->when($status !== null && $status !== HrPosition::FILLED, fn ($query) => $query->where('status', $status))
            ->when($status === HrPosition::FILLED, fn ($query) => $query->where('status', HrPosition::OPEN))
            ->orderBy('title')
            ->paginate(100)
            ->withQueryString();
        $filled = $this->positions->filled($list->getCollection()->pluck('id'));

        if ($status !== null) {
            $list->setCollection($list->getCollection()->filter(fn (HrPosition $position): bool => in_array(Positions::shownStatus($position, $filled[$position->id] ?? 0), [$status], true))->values());
        }

        $open = $request->integer('position') > 0 ? $this->positions->query($actor)->with(['company:id,name', 'department:id,name', 'grade:id,code,name', 'reportsTo:id,title'])->find($request->integer('position')) : null;

        return view('hr.organisation.positions', [
            'summary' => $this->positions->summary($actor),
            'positions' => $list,
            'filled' => $filled,
            'companies' => $companies->values(),
            'companyId' => $companyId,
            'status' => $status,
            'open' => $open,
            'openHolders' => $open === null ? collect() : $this->positions->holders($open),
            'openFilled' => $open === null ? 0 : ($this->positions->filled([$open->id])[$open->id] ?? 0),
            'openRequisitions' => $open === null ? collect() : HrRequisition::query()->where('position_id', $open->id)->latest('id')->limit(20)->get(['id', 'title', 'status', 'headcount']),
            'openFreeForHiring' => $open === null ? 0 : $this->positions->freeForHiring($open),
            'departments' => Department::query()->active()->ordered()->get(['id', 'name']),
            'grades' => $this->organisation->grades()->where('is_active', true)->values(),
            'parents' => $this->positions->query($actor)->where('status', '!=', HrPosition::CLOSED)->orderBy('title')->limit(500)->get(['id', 'title', 'company_id']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, HrPosition $hrPosition): RedirectResponse
    {
        return $this->save($request, $hrPosition);
    }

    /** Puts a person in a position from their staff file, or takes them out of it. */
    public function assign(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $input = $request->validate(['position_id' => ['nullable', 'integer', Rule::exists('hr_positions', 'id')]]);
        $position = ($input['position_id'] ?? null) === null ? null : HrPosition::query()->findOrFail($input['position_id']);
        $back = redirect()->to(route('hr.people.file', $member).'#position');

        try {
            $this->positions->assign($member, $position, $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage());
        }

        return $back->with('hr_status', $position === null ? $member->name.' no longer fills a position.' : $member->name.' now fills "'.$position->title.'".');
    }

    private function save(Request $request, ?HrPosition $position): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'reports_to_position_id' => ['nullable', 'integer', Rule::exists('hr_positions', 'id')],
            'headcount' => ['required', 'integer', 'between:1,500'],
            'status' => ['required', Rule::in(array_keys(HrPosition::STATUSES))],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date'],
        ], ['headcount.between' => 'Budget a position for 1 to 500 people.']);

        foreach (['department_id', 'grade_id', 'reports_to_position_id', 'starts_on', 'ends_on'] as $optional) {
            $input[$optional] ??= null;
        }

        try {
            $saved = $this->positions->save($position, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.organisation.positions.index', $position === null ? [] : ['position' => $position->id]).'#position-form')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.organisation.positions.index', ['position' => $saved->id]).'#position')
            ->with('hr_status', '"'.$saved->title.'" is '.($position === null ? 'added' : 'saved').'.');
    }
}
