<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Payroll\PayAccess;
use App\Hr\Rewards\Benefits;
use App\Hr\Rewards\Bonuses;
use App\Hr\Rewards\CompReviews;
use App\Hr\Rewards\CsvSheet;
use App\Hr\Rewards\JobEvaluation;
use App\Hr\Rewards\PayPosition;
use App\Hr\Rewards\SalaryRanges;
use App\Hr\Rewards\SecondPerson;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeProfile;
use App\Models\HrBenefit;
use App\Models\HrCompany;
use App\Models\HrJobDescription;
use App\Models\HrMinimumWage;
use App\Models\HrSalaryRange;
use App\Models\HrSalaryRangeSet;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Rewards page and what hangs from it: salary range sets and minimum wages, where each person's pay sits in its
 * range, the allowances and benefits catalogue, and job evaluation. All of it is for people holding Manage HR.
 */
class RewardsController extends Controller
{
    /** How long a checked range file is held for applying. */
    public const CHECKED_FILE_MINUTES = 20;

    public function __construct(
        private readonly SalaryRanges $ranges,
        private readonly PayPosition $position,
        private readonly Organisation $organisation,
        private readonly PayAccess $payAccess,
        private readonly HrAccess $access,
        private readonly SecondPerson $second,
    ) {}

    public function index(Request $request, Bonuses $bonuses, CompReviews $reviews): View
    {
        $this->authorizeRewards($request);
        $viewer = $request->user();

        return view('hr.rewards.index', [
            'sets' => $this->ranges->sets(),
            'inForce' => SalaryRanges::setInForce(),
            'wages' => HrMinimumWage::query()->orderBy('country')->orderByDesc('effective_on')->get(),
            'reviews' => $reviews->reviewsFor($viewer),
            'bonusRuns' => $bonuses->runsFor($viewer),
            'bonusRules' => $bonuses->rules(),
            'companies' => $this->organisation->companies()->values(),
            'payCompanies' => $this->payAccess->companies($viewer),
            'companyNames' => HrCompany::query()->pluck('name', 'id'),
            'mayGroup' => $this->access->managesGroup($viewer),
            'grades' => $this->organisation->grades()->values(),
            'viewer' => $request->user(),
        ]);
    }

    /** Everyone's pay against their range, for HR. Opening it is noted in the audit log once. */
    public function payPosition(Request $request): View
    {
        $this->authorizeRewards($request);

        $companies = $this->payAccess->companies($request->user());
        $companyId = $request->integer('company') ?: null;
        $companyId = $companyId !== null && $companies->contains('id', $companyId) ? $companyId : null;

        return view('hr.rewards.pay-position', [
            'rows' => $this->position->everyone($request->user(), $companyId),
            'companies' => $companies,
            'companyId' => $companyId,
        ]);
    }

    public function storeSet(Request $request): RedirectResponse
    {
        $this->authorizeRewards($request);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'effective_on' => ['required', 'date'],
            'company_kind' => ['nullable', Rule::in(array_keys(HrCompany::KINDS))],
            'city_tier' => ['nullable', 'string', 'max:20'],
        ]);

        $set = $this->ranges->createSet($input, $request->user());

        return redirect()->route('hr.rewards.range-sets.show', $set)->with('hr_status', 'The range set is created. Add its ranges, then ask for approval.');
    }

    public function showSet(Request $request, HrSalaryRangeSet $rangeSet): View
    {
        $this->authorizeRewards($request);

        return $this->setView($request, $rangeSet, null, null);
    }

    public function rangeTemplate(Request $request): StreamedResponse
    {
        $this->authorizeRewards($request);

        return $this->csvDownload($this->ranges->template(), 'salary-ranges.csv');
    }

    public function storeRange(Request $request, HrSalaryRangeSet $rangeSet): RedirectResponse
    {
        $this->authorizeRewards($request);

        $input = $request->validate([
            'grade_id' => ['required', 'integer', Rule::exists('hr_grades', 'id')],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'city_tier' => ['nullable', 'string', 'max:20'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'min' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'mid' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'max' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ]);

        try {
            $this->ranges->saveRange($rangeSet, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage())->withInput();
        }

        return back()->with('hr_status', 'The range is saved.');
    }

    public function destroyRange(Request $request, HrSalaryRange $salaryRange): RedirectResponse
    {
        $this->authorizeRewards($request);

        try {
            $this->ranges->removeRange($salaryRange, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The range is removed.');
    }

    /** Step 1 of a range file: checks every row and saves nothing. The rows are held encrypted for a few minutes. */
    public function checkRanges(Request $request, HrSalaryRangeSet $rangeSet): View|RedirectResponse
    {
        $this->authorizeRewards($request);

        $request->validate(['file' => ['required', 'file', 'max:2048', 'extensions:csv,txt']], [
            'file.extensions' => 'Upload a CSV file. In Excel, use Save as and choose CSV UTF-8.',
        ]);

        try {
            $rows = CsvSheet::read((string) $request->file('file')->get(), SalaryRanges::COLUMNS, SalaryRanges::REQUIRED);
            $checked = $this->ranges->check($rangeSet, $rows, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.rewards.range-sets.show', $rangeSet)->with('hr_error', $denied->getMessage());
        }

        $token = null;

        if ($checked['ranges'] !== []) {
            $token = Str::random(40);
            Cache::put($this->cacheKey($request, 'ranges', $token), Crypt::encryptString((string) json_encode(['set' => $rangeSet->id, 'rows' => $rows])), now()->addMinutes(self::CHECKED_FILE_MINUTES));
        }

        return $this->setView($request, $rangeSet, $checked, $token);
    }

    /** Step 2: checks the held rows again and saves the ones without problems. */
    public function applyRanges(Request $request, HrSalaryRangeSet $rangeSet): RedirectResponse
    {
        $this->authorizeRewards($request);

        $input = $request->validate(['token' => ['required', 'string', 'size:40', 'alpha_num']]);
        $kept = Cache::pull($this->cacheKey($request, 'ranges', $input['token']));
        $file = is_string($kept) ? json_decode(Crypt::decryptString($kept), true) : null;

        if (! is_array($file) || (int) $file['set'] !== $rangeSet->id) {
            return redirect()->route('hr.rewards.range-sets.show', $rangeSet)->with('hr_error', 'The checked file is no longer held: it is kept for '.self::CHECKED_FILE_MINUTES.' minutes and applied once. Upload it again.');
        }

        try {
            $result = $this->ranges->apply($rangeSet, $file['rows'], $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.rewards.range-sets.show', $rangeSet)->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.rewards.range-sets.show', $rangeSet)->with('hr_status', count($result['ranges']).' '.(count($result['ranges']) === 1 ? 'range' : 'ranges').' saved.'
            .($result['errors'] !== [] ? ' Rows with a problem were left out.' : ''));
    }

    public function submitSet(Request $request, HrSalaryRangeSet $rangeSet): RedirectResponse
    {
        $this->authorizeRewards($request);

        try {
            $this->ranges->submit($rangeSet, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The others in HR are asked to approve the set.');
    }

    public function approveSet(Request $request, HrSalaryRangeSet $rangeSet): RedirectResponse
    {
        $this->authorizeRewards($request);

        try {
            $this->ranges->approve($rangeSet, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The range set is approved. It is in force from '.$rangeSet->effective_on->format('j M Y').'.');
    }

    public function storeWage(Request $request): RedirectResponse
    {
        $this->authorizeRewards($request);

        $input = $request->validate([
            'country' => ['required', 'string', 'size:2', 'alpha'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'monthly_amount' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'effective_on' => ['required', 'date'],
        ]);

        $this->position->saveMinimumWage($input, $request->user());

        return redirect()->to(route('hr.rewards.index').'#minimum-wages')->with('hr_status', 'The minimum wage of '.strtoupper($input['country']).' is saved.');
    }

    public function destroyWage(Request $request, HrMinimumWage $minimumWage): RedirectResponse
    {
        $this->authorizeRewards($request);
        $this->position->removeMinimumWage($minimumWage, $request->user());

        return redirect()->to(route('hr.rewards.index').'#minimum-wages')->with('hr_status', 'The minimum wage is removed.');
    }

    public function benefits(Request $request): View
    {
        $this->authorizeRewards($request);
        $scope = $this->payAccess->scope($request->user());

        $enrolments = $scope->constrainByUser(EmployeeBenefit::query())
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', LeaveDesk::today()->toDateString()))
            ->with(['user:id,name', 'benefit:id,name,frequency'])
            ->orderBy('benefit_id')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        $this->position->noteListViewed($request->user(), 'benefit enrolments', $enrolments->total(), ['benefits']);

        return view('hr.rewards.benefits', [
            'benefits' => HrBenefit::query()->with(['gradeFrom:id,code', 'gradeTo:id,code'])->withCount('enrolments')->orderBy('name')->get(),
            'enrolments' => $enrolments,
            'grades' => $this->organisation->grades()->values(),
            'staff' => $scope->constrainUsers(Departments::staff(User::query()))->whereKeyNot($request->user()->id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function storeBenefit(Request $request, Benefits $benefits): RedirectResponse
    {
        $this->authorizeRewards($request);
        $benefit = $benefits->save(null, $this->benefitInput($request), $request->user());

        return redirect()->route('hr.rewards.benefits')->with('hr_status', $benefit->name.' is added to the catalogue.');
    }

    public function updateBenefit(Request $request, HrBenefit $benefit, Benefits $benefits): RedirectResponse
    {
        $this->authorizeRewards($request);
        $benefits->save($benefit, $this->benefitInput($request), $request->user());

        return redirect()->route('hr.rewards.benefits')->with('hr_status', $benefit->name.' is saved.');
    }

    public function enrol(Request $request, Benefits $benefits): RedirectResponse
    {
        $this->authorizeRewards($request);

        $input = $request->validate([
            'member' => ['required', 'integer'],
            'benefit_id' => ['required', 'integer', Rule::exists('hr_benefits', 'id')],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'starts_on' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $person = Departments::staff(User::query())->findOrFail((int) $input['member']);
        $benefit = HrBenefit::query()->findOrFail((int) $input['benefit_id']);

        try {
            $benefits->enrol($person, $benefit, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage())->withInput();
        }

        return back()->with('hr_status', $person->name.' is enrolled in '.$benefit->name.'.');
    }

    public function endEnrolment(Request $request, EmployeeBenefit $enrolment, Benefits $benefits): RedirectResponse
    {
        $this->authorizeRewards($request);
        $input = $request->validate(['ends_on' => ['required', 'date']]);

        try {
            $benefits->end($enrolment, $input['ends_on'], $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return back()->with('hr_status', 'The enrolment ends on '.$input['ends_on'].'.');
    }

    public function jobs(Request $request, JobEvaluation $evaluation): View
    {
        Gate::authorize(HrAccess::PERMISSION);

        $descriptions = HrJobDescription::query()->with(['department:id,name', 'suggestedGrade:id,code,name'])->orderBy('title')->get();
        $assigned = EmployeeProfile::query()->whereNotNull('jd_id')->selectRaw('jd_id, count(*) as people')->groupBy('jd_id')->pluck('people', 'jd_id');

        return view('hr.rewards.jobs', [
            'descriptions' => $descriptions,
            'assigned' => $assigned,
            'factors' => $evaluation->factors(),
            'bands' => $evaluation->bands(),
            'grades' => $this->organisation->grades()->values(),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'staff' => $this->access->managed($request->user())->constrainUsers(Departments::staff(User::query()))->whereKeyNot($request->user()->id)->orderBy('name')->get(['id', 'name']),
            'mayEditLibrary' => $this->access->managesGroup($request->user()),
            'editing' => $request->integer('edit') > 0 ? $descriptions->firstWhere('id', $request->integer('edit')) : null,
        ]);
    }

    public function compareJobs(Request $request, JobEvaluation $evaluation): View
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate(['a' => ['required', 'integer'], 'b' => ['required', 'integer']]);
        $load = fn (int $id): HrJobDescription => HrJobDescription::query()->with(['department:id,name', 'suggestedGrade:id,code,name'])->findOrFail($id);

        return view('hr.rewards.jobs-compare', ['a' => $load((int) $input['a']), 'b' => $load((int) $input['b']), 'factors' => $evaluation->factors()]);
    }

    public function storeJob(Request $request, JobEvaluation $evaluation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $description = $evaluation->save(null, $this->jobInput($request), $request->user());

        return redirect()->to(route('hr.rewards.jobs').'#library')->with('hr_status', $description->title.' is saved with '.$description->points.' points.');
    }

    public function updateJob(Request $request, HrJobDescription $jobDescription, JobEvaluation $evaluation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $evaluation->save($jobDescription, $this->jobInput($request), $request->user());

        return redirect()->to(route('hr.rewards.jobs').'#library')->with('hr_status', $jobDescription->title.' is saved with '.$jobDescription->points.' points.');
    }

    public function saveFactors(Request $request, JobEvaluation $evaluation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'factors' => ['required', 'array'],
            'factors.*.label' => ['nullable', 'string', 'max:60'],
            'factors.*.max' => ['required', 'integer', 'min:0', 'max:1000'],
            'bands' => ['nullable', 'array', 'max:'.JobEvaluation::MAX_BANDS],
            'bands.*.from' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'bands.*.grade_id' => ['nullable', 'integer'],
        ]);

        $evaluation->saveSettings($input['factors'], array_values($input['bands'] ?? []), $request->user());

        return redirect()->to(route('hr.rewards.jobs').'#factors')->with('hr_status', 'The factors and grade bands are saved.');
    }

    public function assignJob(Request $request, JobEvaluation $evaluation): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'member' => ['required', 'integer'],
            'jd_id' => ['nullable', 'integer', Rule::exists('hr_job_descriptions', 'id')],
        ]);

        $person = Departments::staff(User::query())->findOrFail((int) $input['member']);
        $description = empty($input['jd_id']) ? null : HrJobDescription::query()->findOrFail((int) $input['jd_id']);

        try {
            $evaluation->assign($person, $description, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.rewards.jobs').'#assign')->with('hr_status', $description === null ? $person->name.' no longer has a job description.' : $person->name.' now has the job description '.$description->title.'.');
    }

    /** @return array<string, mixed> */
    private function benefitInput(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:300'],
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
            'grade_from_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'grade_to_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'is_limit' => ['nullable', 'boolean'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'frequency' => ['required', Rule::in(array_keys(HrBenefit::FREQUENCIES))],
            'is_active' => ['nullable', 'boolean'],
        ]) + ['is_limit' => false, 'is_active' => false];
    }

    /** @return array<string, mixed> */
    private function jobInput(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'suggested_grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'body' => ['nullable', 'string', 'max:20000'],
            'scores' => ['nullable', 'array'],
            'scores.*' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $checked
     */
    private function setView(Request $request, HrSalaryRangeSet $set, ?array $checked, ?string $token): View
    {
        $viewer = $request->user();
        $scope = $this->payAccess->scope($viewer);
        $set->load(['ranges' => fn ($query) => $query->with(['grade:id,code,name,sort_order', 'company:id,name']), 'preparer:id,name', 'approver:id,name']);

        return view('hr.rewards.range-set', [
            'set' => $set,
            'ranges' => $set->ranges
                ->filter(fn (HrSalaryRange $range): bool => $range->company_id === null || $scope->coversCompany($range->company_id))
                ->sortBy(fn (HrSalaryRange $range): string => str_pad((string) ($range->grade?->sort_order ?? 0), 6, '0', STR_PAD_LEFT).($range->grade?->code ?? '').($range->company?->name ?? ''))->values(),
            'grades' => $this->organisation->grades()->values(),
            'companies' => app(HrScopes::class)->companiesFor($viewer),
            'checked' => $checked,
            'token' => $token,
            'viewer' => $viewer,
            'mayGroup' => $this->access->managesGroup($viewer),
            'mayApprove' => ! $set->isApproved() && $this->second->mayApprove($set->prepared_by, $viewer, group: true),
        ]);
    }

    /**
     * HR at all, and HR whose access includes pay for somebody: the Rewards pages show pay, ranges and benefits.
     * Job descriptions are not pay and stay open to all HR.
     */
    private function authorizeRewards(Request $request): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeAny($request->user());
    }

    private function csvDownload(string $csv, string $name): StreamedResponse
    {
        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    private function cacheKey(Request $request, string $what, string $token): string
    {
        return 'hr-rewards-'.$what.':'.$request->user()->id.':'.$token;
    }
}
