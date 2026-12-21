<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Performance\Appraisals;
use App\Hr\Performance\Calibration;
use App\Hr\Performance\Cycles;
use App\Hr\Performance\Goals;
use App\Hr\Performance\ImprovementPlans;
use App\Hr\Performance\PerformanceAccess;
use App\Hr\Performance\PerformanceReports;
use App\Hr\Performance\RatingImport;
use App\Hr\Performance\Scoring;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\HrCompany;
use App\Models\HrGoal;
use App\Models\HrPip;
use App\Models\HrRating;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Performance: goal setting, the mid-year check-in, the appraisal, calibration, the 9-box, improvement plans, reports
 * and loading earlier ratings. Everyone sees their own; managers their team; HR the people they look after; a country
 * or general manager where their people stand and their final ratings, read only.
 */
class PerformanceController extends Controller
{
    /** How long a checked ratings file is held for applying. */
    public const CHECKED_FILE_MINUTES = 15;

    public function __construct(
        private readonly PerformanceAccess $access,
        private readonly Cycles $cycles,
        private readonly Goals $goals,
        private readonly Appraisals $appraisals,
        private readonly Calibration $calibration,
        private readonly ImprovementPlans $plans,
    ) {}

    public function index(Request $request, PerformanceReports $reports, HrAccess $hrAccess, HrScopes $scopes): View
    {
        $user = $request->user();
        $manages = $this->access->manages($user);
        $isViewer = ! $manages && $hrAccess->isViewer($user);
        $open = $this->cycles->open();
        $working = $open->isNotEmpty()
            ? $open
            : HrAppraisalCycle::query()->where('status', HrAppraisalCycle::CLOSED)->where('year', HrAppraisalCycle::query()->where('status', HrAppraisalCycle::CLOSED)->max('year'))->get();
        $cycle = $this->cycles->currentFor($user)
            ?? $working->first(fn (HrAppraisalCycle $listed): bool => $this->cycles->covers($listed, $user))
            ?? $working->first();
        $workingIds = $working->pluck('id')->all();
        $mine = $cycle === null ? null : $cycle->appraisals()->with(['goals', 'competencies'])->where('user_id', $user->id)->first();
        $teamIds = $this->access->teamIds($user);
        $team = $workingIds === [] || $teamIds === [] ? collect() : $this->appraisalsOf($workingIds, $teamIds);
        $headOf = Department::query()->where('head_user_id', $user->id)->pluck('id')->all();
        $department = $workingIds === [] || $headOf === [] ? collect() : $this->appraisalsOf($workingIds, User::query()->whereIn('department_id', $headOf)->where('id', '!=', $user->id)->pluck('id')->all());

        $reads = $manages || $isViewer;
        $scope = $manages ? $hrAccess->managed($user) : $hrAccess->visible($user);
        $hrCycles = $reads ? $this->cycles->visibleTo($user) : collect();
        $hrCycle = $hrCycles->firstWhere('id', $request->integer('cycle'))
            ?? $hrCycles->first(fn (HrAppraisalCycle $listed): bool => $listed->isOpen())
            ?? $hrCycles->first();
        $filters = [
            'company' => $request->integer('company') ?: null,
            'department' => $request->integer('department') ?: null,
            'manager' => $request->integer('manager') ?: null,
            'q' => trim((string) $request->query('q', '')),
        ];
        $everyone = $hrCycle === null ? null : $this->everyoneIn($hrCycle, $scope, $filters);
        $years = $reads ? $reports->years() : [];
        $year = (int) ($request->integer('year') ?: ($years[0] ?? LeaveDesk::today()->year));

        return view('hr.performance.index', [
            'manages' => $manages,
            'isViewer' => $isViewer,
            'reads' => $reads,
            'cycle' => $cycle,
            'mine' => $mine,
            'myRatings' => HrRating::query()->where('user_id', $user->id)->orderByDesc('year')->get(),
            'team' => $team,
            'teamBox' => $this->calibration->nineBox($team),
            'goalTree' => $mine === null ? collect() : HrGoal::query()->where('appraisal_id', $mine->id)->with('children.appraisal.user:id,name')->orderBy('id')->get(),
            'calibrate' => $this->calibration->waitingFor($user, $working->where('status', HrAppraisalCycle::CALIBRATION)->values()),
            'pipDecisions' => $manages ? $this->awaitingPipDecision($user, $workingIds, $scope) : $this->plans->awaitingDecision($department->where('user_id', '!=', $user->id)),
            'cycles' => $hrCycles,
            'manageableCycles' => $manages ? $hrCycles->filter(fn (HrAppraisalCycle $listed): bool => $this->cycles->managesCycle($user, $listed))->pluck('id')->all() : [],
            'cycleAudience' => $hrCycles->mapWithKeys(fn (HrAppraisalCycle $listed): array => [$listed->id => $this->cycles->audienceLabel($listed)])->all(),
            'audiences' => $manages ? $this->audienceChoices($user, $hrAccess, $scopes) : [],
            'hrCycle' => $hrCycle,
            'all' => $everyone === null ? null : (clone $everyone)->with('user:id,name,reports_to_id,department_id')
                ->join('users as appraised', 'appraised.id', '=', 'hr_appraisals.user_id')
                ->orderBy('appraised.name')
                ->select('hr_appraisals.*')
                ->paginate(50, ['*'], 'people')
                ->withQueryString()
                ->fragment('company'),
            'allCounts' => $everyone === null ? null : (clone $everyone)->toBase()->selectRaw(
                'count(*) as people, '
                .'sum(case when goals_status = ? then 1 else 0 end) as goals_approved, '
                .'sum(case when self_submitted_at is not null then 1 else 0 end) as self_sent, '
                .'sum(case when manager_submitted_at is not null then 1 else 0 end) as manager_sent',
                [HrAppraisal::GOALS_APPROVED],
            )->first(),
            'allBox' => $everyone === null || ! $manages ? null : $this->calibration->nineBoxCounts(clone $everyone),
            'hrConfirm' => $everyone === null || ! $manages ? collect() : (clone $everyone)->with('user:id,name')
                ->whereNotNull('calibrated_rating')
                ->where('calibrated_rating', '>', Scoring::HR_CONFIRM_ABOVE)
                ->whereNull('hr_confirmed_at')
                ->limit(200)
                ->get()
                ->sortBy('user.name')
                ->values(),
            'filters' => $filters,
            'filterCompanies' => $reads ? $scopes->companiesFor($user, managedOnly: $manages) : collect(),
            'filterDepartments' => $reads ? Department::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'filterManagers' => $everyone === null ? collect() : User::query()
                ->whereIn('id', (clone $everyone)->join('users as rated', 'rated.id', '=', 'hr_appraisals.user_id')->whereNotNull('rated.reports_to_id')->select('rated.reports_to_id'))
                ->orderBy('name')
                ->get(['id', 'name']),
            'years' => $years,
            'report' => $reads ? $reports->summary($year, $scope) : null,
            'pips' => $manages ? $scope->constrainByUser(HrPip::query()->with('user:id,name'))->orderByDesc('id')->limit(200)->get() : collect(),
        ]);
    }

    public function show(Request $request, HrAppraisal $appraisal): View
    {
        $appraisal->load(['user', 'cycle', 'goals.parent', 'competencies', 'calibrationSteps.actor:id,name', 'pip']);
        $user = $request->user();
        abort_unless($this->access->canSee($user, $appraisal), 403);

        $isPerson = $user->id === $appraisal->user_id;

        return view('hr.performance.show', [
            'appraisal' => $appraisal,
            'cycle' => $appraisal->cycle,
            'isPerson' => $isPerson,
            'isManager' => $this->access->canRateAsManager($user, $appraisal->user),
            'canCalibrate' => $appraisal->cycle->status === HrAppraisalCycle::CALIBRATION && $this->access->canCalibrate($user, $appraisal),
            'inPlaceOfLevel' => $appraisal->cycle->status === HrAppraisalCycle::CALIBRATION && $this->access->substitutesAt($user, $appraisal),
            'canCloseWithoutRating' => ! $isPerson && $this->access->managesPerson($user, $appraisal->user)
                && ! in_array($appraisal->cycle->status, [HrAppraisalCycle::DRAFT, HrAppraisalCycle::CLOSED], true)
                && ! in_array($appraisal->calibration_level, ['done', PerformanceAccess::CLOSED_WITHOUT_RATING], true),
            'canDecidePip' => $this->plans->canDecide($user, $appraisal) && $this->plans->flagged($appraisal) && $appraisal->pip_decision === null,
            'canSeePip' => $appraisal->pip !== null && $this->plans->canSee($user, $appraisal->pip),
            'flagged' => $this->plans->flagged($appraisal),
            'parents' => $isPerson ? $this->goals->parentChoices($appraisal) : collect(),
            'levels' => $this->access->levels($appraisal->user),
            'manages' => $this->access->managesPerson($user, $appraisal->user),
        ]);
    }

    public function storeCycle(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'name' => ['nullable', 'string', 'max:120'],
            'cut_off_on' => ['nullable', 'date'],
            'audience' => ['nullable', 'string', 'max:30', 'regex:/^(group|country:[A-Za-z]{2}|company:\d+)$/'],
            ...$this->dateRules(),
        ]);
        [$kind, $value] = array_pad(explode(':', (string) ($input['audience'] ?? 'group'), 2), 2, null);
        $input['company_id'] = $kind === 'company' ? (int) $value : null;
        $input['country'] = $kind === 'country' ? strtoupper((string) $value) : null;

        return $this->attempt(fn () => $this->cycles->create($input, $request->user()), 'cycles', 'The cycle is set up as a draft. Check its dates, then open goal setting.');
    }

    public function updateCycle(Request $request, HrAppraisalCycle $cycle): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'cut_off_on' => ['required', 'date'],
            'goal_weight' => ['required', 'integer', 'min:0', 'max:100'],
            'competency_weight' => ['required', 'integer', 'min:0', 'max:100'],
            'competencies' => ['required', 'string', 'max:2000'],
            ...$this->dateRules(),
        ]);

        return $this->attempt(fn () => $this->cycles->update($cycle, $input, $request->user()), 'cycles', 'The cycle is saved.');
    }

    public function advanceCycle(Request $request, HrAppraisalCycle $cycle): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        try {
            $told = $this->cycles->advance($cycle, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('cycles')->with('hr_error', $denied->getMessage());
        }

        return $this->back('cycles')->with('hr_status', $cycle->status === HrAppraisalCycle::CLOSED
            ? 'The cycle is closed and the final ratings are saved.'
            : 'The cycle is now in '.lcfirst($cycle->phaseLabel()).'. '.$told.' '.($told === 1 ? 'person was' : 'people were').' told in the bell.');
    }

    public function storeGoal(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate($this->goalRules());

        return $this->attemptOn($appraisal, fn () => $this->goals->add($appraisal, $input, $request->user()), 'goals', 'The goal is added.');
    }

    public function updateGoal(Request $request, HrGoal $goal): RedirectResponse
    {
        $input = $request->validate($this->goalRules());

        return $this->attemptOn($goal->appraisal, fn () => $this->goals->update($goal, $input, $request->user()), 'goals', 'The goal is saved.');
    }

    public function destroyGoal(Request $request, HrGoal $goal): RedirectResponse
    {
        return $this->attemptOn($goal->appraisal, fn () => $this->goals->remove($goal, $request->user()), 'goals', 'The goal is removed.');
    }

    public function submitGoals(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        return $this->attemptOn($appraisal, fn () => $this->goals->submit($appraisal, $request->user()), 'goals', 'Your goals are sent to your manager.');
    }

    public function decideGoals(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'return', 'reopen'])],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->attemptOn($appraisal, fn () => $this->goals->decide($appraisal, $input['decision'], $input['comment'] ?? null, $request->user()), 'goals', match ($input['decision']) {
            'approve' => 'The goals are approved and locked.',
            'return' => 'The goals are returned with your comment.',
            default => 'The goals are reopened for changes.',
        });
    }

    public function checkIn(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate(['notes' => ['required', 'array'], 'notes.*' => ['nullable', 'string', 'max:1000']]);

        return $this->attemptOn($appraisal, fn () => $this->goals->checkIn($appraisal, $input['notes'], $request->user()), 'check-in', 'Your check-in notes are saved.');
    }

    public function rateSelf(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate($this->ratingRules());
        $submit = $request->boolean('submit');

        return $this->attemptOn($appraisal, fn () => $this->appraisals->rateSelf($appraisal, $input, $submit, $request->user()), 'ratings', $submit ? 'Your self rating is sent to your manager.' : 'Your ratings are saved as a draft.');
    }

    public function rateAsManager(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate($this->ratingRules());
        $submit = $request->boolean('submit');

        return $this->attemptOn($appraisal, fn () => $this->appraisals->rateAsManager($appraisal, $input, $submit, $request->user()), 'ratings', $submit ? 'Your ratings are sent. The overall rating goes to calibration.' : 'Your ratings are saved as a draft.');
    }

    public function calibrate(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate([
            'rating' => ['nullable', 'string', 'max:4'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'potential' => ['nullable', Rule::in(array_keys(HrAppraisal::POTENTIALS))],
        ]);

        return $this->attemptOn($appraisal, fn () => $this->calibration->step($appraisal, $input, $request->user()), 'calibration', 'The rating is calibrated and passed on.');
    }

    public function closeWithoutRating(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->attemptOn($appraisal, fn () => $this->cycles->closeWithoutRating($appraisal, $input['reason'], $request->user()), 'calibration', 'The appraisal is closed without a rating.');
    }

    public function decidePip(Request $request, HrAppraisal $appraisal): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['pip', 'no_pip'])],
            'objectives' => ['nullable', 'string', 'max:3000'],
            'support' => ['nullable', 'string', 'max:3000'],
            'review_dates' => ['nullable', 'array', 'max:6'],
            'review_dates.*' => ['nullable', 'date'],
        ]);

        return $this->attemptOn($appraisal, fn () => $this->plans->decide($appraisal, $input, $request->user()), 'pip', $input['decision'] === 'pip' ? 'The improvement plan is set and the person is told.' : 'Noted: no improvement plan.');
    }

    /** One improvement plan. Each look by someone other than the person is written to the audit log. */
    public function showPip(Request $request, HrPip $pip): View
    {
        $pip->load('user:id,name,reports_to_id,department_id', 'user.employeeProfile', 'appraisal.cycle:id,name,year');
        abort_unless($this->plans->canSee($request->user(), $pip), 403);

        $this->plans->noteViewed($request->user(), $pip);

        return view('hr.performance.pip', ['pip' => $pip, 'canUpdate' => $this->plans->canUpdate($request->user(), $pip)]);
    }

    public function updatePip(Request $request, HrPip $pip): RedirectResponse
    {
        $pip->loadMissing('user.employeeProfile');
        abort_unless($this->plans->canSee($request->user(), $pip), 403);

        $input = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(HrPip::OUTCOMES))],
            'outcome_note' => ['nullable', 'string', 'max:3000'],
            'support' => ['nullable', 'string', 'max:3000'],
            'review_dates' => ['nullable', 'array', 'max:6'],
            'review_dates.*' => ['nullable', 'date'],
        ]);

        try {
            $this->plans->update($pip, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.performance.pips.show', $pip)->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.performance.pips.show', $pip)->with('hr_status', 'The improvement plan is saved.');
    }

    public function ratingsTemplate(RatingImport $import): StreamedResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $csv = $import->template();

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'ratings-upload.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Step 1: checks the file and shows what would be saved. Nothing is saved; the rows are held briefly, encrypted. */
    public function checkRatings(Request $request, RatingImport $import): View|RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $request->validate([
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
        ], [
            'file.extensions' => 'Upload a CSV file. In Excel, use Save as and choose CSV UTF-8.',
            'file.max' => 'The file is larger than 2 MB. Split it into smaller files.',
        ]);

        try {
            $rows = $import->read((string) $request->file('file')->get());
        } catch (LeaveDenied $denied) {
            return $this->back('import')->with('hr_error', $denied->getMessage());
        }

        $checked = $import->check($rows, $request->user());
        $token = null;

        if ($checked['ratings'] !== []) {
            $token = Str::random(40);
            Cache::put($this->cacheKey($request, $token), Crypt::encryptString((string) json_encode($rows)), now()->addMinutes(self::CHECKED_FILE_MINUTES));
        }

        return view('hr.performance.import', ['checked' => $checked, 'token' => $token]);
    }

    /** Step 2: checks the same rows again and saves the good ones. */
    public function applyRatings(Request $request, RatingImport $import): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['token' => ['required', 'string', 'size:40', 'alpha_num']]);
        $kept = Cache::pull($this->cacheKey($request, $input['token']));

        if (! is_string($kept)) {
            return $this->back('import')->with('hr_error', 'The checked file is no longer held: it is kept for '.self::CHECKED_FILE_MINUTES.' minutes and applied once. Upload it again.');
        }

        /** @var list<array{row: int, cells: array<string, string>}> $rows */
        $rows = json_decode(Crypt::decryptString($kept), true);
        $summary = $import->apply($rows, $request->user());

        return $this->back('import')->with('hr_status', $summary['saved'].' '.($summary['saved'] === 1 ? 'rating' : 'ratings').' saved'
            .($summary['errors'] === [] ? '.' : '. Rows with problems were left out.'));
    }

    /**
     * Appraisals in the given cycles with what the lists and the 9-box show, for some people.
     *
     * @param  list<int>  $cycleIds
     * @param  list<int>  $userIds
     * @return Collection<int, HrAppraisal>
     */
    private function appraisalsOf(array $cycleIds, array $userIds): Collection
    {
        return HrAppraisal::query()
            ->whereIn('cycle_id', $cycleIds)
            ->whereIn('user_id', $userIds)
            ->with('user:id,name,reports_to_id,department_id')
            ->get()
            ->sortBy('user.name')
            ->values();
    }

    /**
     * Everyone in a cycle the reader reaches, narrowed by the filters, as a query: the list pages through it and the
     * counts and the 9-box are worked out from it in the database.
     *
     * @param  array{company: int|null, department: int|null, manager: int|null, q: string}  $filters
     * @return Builder<HrAppraisal>
     */
    private function everyoneIn(HrAppraisalCycle $cycle, Scope $scope, array $filters): Builder
    {
        $query = HrAppraisal::query()->where('hr_appraisals.cycle_id', $cycle->id);
        $scope->constrainByUser($query, 'hr_appraisals.user_id');

        return $query
            ->when($filters['company'] !== null, fn ($inCompany) => $inCompany->whereIn('hr_appraisals.user_id', fn ($profiles) => $profiles->select('user_id')->from('employee_profiles')->where('company_id', $filters['company'])))
            ->when($filters['department'] !== null || $filters['manager'] !== null || $filters['q'] !== '', fn ($byPerson) => $byPerson->whereIn('hr_appraisals.user_id', fn ($people) => $people->select('id')->from('users')
                ->when($filters['department'] !== null, fn ($inDepartment) => $inDepartment->where('department_id', $filters['department']))
                ->when($filters['manager'] !== null, fn ($underManager) => $underManager->where('reports_to_id', $filters['manager']))
                ->when($filters['q'] !== '', fn ($named) => $named->where('name', 'like', '%'.addcslashes($filters['q'], '%_\\').'%'))));
    }

    /**
     * Flagged ratings still waiting for an improvement plan decision, among the people an HR person looks after.
     *
     * @param  list<int>  $cycleIds
     * @return Collection<int, HrAppraisal>
     */
    private function awaitingPipDecision(User $actor, array $cycleIds, Scope $scope): Collection
    {
        if ($cycleIds === []) {
            return collect();
        }

        $query = HrAppraisal::query()
            ->whereIn('cycle_id', $cycleIds)
            ->where('user_id', '!=', $actor->id)
            ->whereNull('pip_decision')
            ->whereRaw('coalesce(final_rating, calibrated_rating) <= ?', [Scoring::PIP_AT_OR_BELOW])
            ->with('user:id,name');

        return $scope->constrainByUser($query)->limit(200)->get()->filter(fn (HrAppraisal $appraisal): bool => $this->plans->flagged($appraisal))->sortBy('user.name')->values();
    }

    /**
     * Who a new cycle can be for: the whole group for group HR, each country whose companies the person all looks
     * after, and each company they look after.
     *
     * @return array<string, string>
     */
    private function audienceChoices(User $actor, HrAccess $hrAccess, HrScopes $scopes): array
    {
        $choices = $hrAccess->managesGroup($actor) ? ['group' => 'Whole group'] : [];
        $companies = $scopes->companiesFor($actor);
        $all = HrCompany::query()->get(['id', 'country']);

        foreach ($companies->pluck('country')->filter()->unique()->sort() as $country) {
            if ($all->where('country', $country)->every(fn (HrCompany $company): bool => $hrAccess->managesCompany($actor, $company->id))) {
                $choices['country:'.$country] = 'Everyone in country '.$country;
            }
        }

        foreach ($companies as $company) {
            $choices['company:'.$company->id] = $company->name.($company->kind === 'branch' ? ' (branch)' : ' with its branches');
        }

        return $choices;
    }

    /** @return array<string, list<string>> */
    private function dateRules(): array
    {
        return array_map(fn (): array => ['nullable', 'date'], Cycles::DATES);
    }

    /** @return array<string, list<mixed>> */
    private function goalRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'measure' => ['nullable', 'string', 'max:300'],
            'weight' => ['required', 'integer', 'min:1', 'max:100'],
            'due_on' => ['nullable', 'date'],
            'parent_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, list<string>> */
    private function ratingRules(): array
    {
        return [
            'goals' => ['nullable', 'array'],
            'goals.*.rating' => ['nullable', 'string', 'max:4'],
            'goals.*.comment' => ['nullable', 'string', 'max:2000'],
            'competencies' => ['nullable', 'array'],
            'competencies.*.rating' => ['nullable', 'string', 'max:4'],
            'competencies.*.comment' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Runs an action on an appraisal the actor may see, and goes back to its page.
     *
     * @param  callable(): mixed  $action
     */
    private function attemptOn(HrAppraisal $appraisal, callable $action, string $anchor, string $done): RedirectResponse
    {
        $appraisal->loadMissing('user', 'cycle');
        abort_unless($this->access->canSee(request()->user(), $appraisal), 403);
        $back = redirect()->to(route('hr.performance.show', $appraisal).'#'.$anchor);

        try {
            $action();
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage())->withInput();
        }

        return $back->with('hr_status', $done);
    }

    /**
     * @param  callable(): mixed  $action
     */
    private function attempt(callable $action, string $anchor, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (LeaveDenied $denied) {
            return $this->back($anchor)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back($anchor)->with('hr_status', $done);
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.performance.index').'#'.$anchor);
    }

    private function cacheKey(Request $request, string $token): string
    {
        return 'hr-ratings-upload:'.$request->user()->id.':'.$token;
    }
}
