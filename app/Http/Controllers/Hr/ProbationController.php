<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Probation\ProbationRules;
use App\Hr\Probation\Probations;
use App\Http\Controllers\Controller;
use App\Models\HrCompany;
use App\Models\HrProbationReview;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Probation decisions, under Movements. HR sees the probations ending in the next 30 days and those past their end
 * with no decision, and sets the longest probation per company. A review page is where the manager recommends and HR
 * approves; the manager reaches it from the bell, HR from the list.
 */
class ProbationController extends Controller
{
    public function __construct(
        private readonly Probations $probations,
        private readonly ProbationRules $rules,
        private readonly Organisation $organisation,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $actor = $request->user();
        $companies = $this->organisation->companiesFor($actor);

        return view('hr.movements.probation', [
            'due' => $this->probations->due($actor),
            'companies' => $companies,
            'maxMonths' => $companies->mapWithKeys(fn (HrCompany $company): array => [$company->id => $this->rules->maxMonths($company->id)]),
            'saved' => $this->rules->saved(),
            'today' => LeaveDesk::today(),
        ]);
    }

    public function show(Request $request, HrProbationReview $hrProbationReview): View
    {
        $actor = $request->user();
        $hrProbationReview->load(['user.employeeProfile.company', 'user.reportsTo:id,name', 'recommender:id,name', 'decider:id,name']);
        abort_unless($this->probations->canSee($actor, $hrProbationReview), 403);
        $person = $hrProbationReview->user;

        return view('hr.movements.probation-review', [
            'review' => $hrProbationReview,
            'person' => $person,
            'profile' => $person->employeeProfile,
            'latestEnd' => $this->probations->latestEnd($person),
            'canRecommend' => $this->probations->canRecommend($actor, $hrProbationReview),
            'canApprove' => $this->probations->canApprove($actor, $hrProbationReview),
            'isHr' => $this->access->managesPerson($actor, $person),
            'earlier' => HrProbationReview::query()->where('user_id', $person->id)->whereKeyNot($hrProbationReview->id)
                ->with(['recommender:id,name', 'decider:id,name'])->latest('id')->limit(10)->get(),
        ]);
    }

    public function start(Request $request, User $member): RedirectResponse
    {
        try {
            $review = $this->probations->start($member, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.movements.probation.index')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.movements.probation.show', $review)->with('hr_status', 'The review is open. '.($this->probations->recommenders($member)->contains('id', $request->user()->id) ? 'Recommend below.' : 'The manager is asked to recommend.'));
    }

    public function recommend(Request $request, HrProbationReview $hrProbationReview): RedirectResponse
    {
        abort_unless($this->probations->canSee($request->user(), $hrProbationReview->loadMissing('user')), 403);
        $input = $request->validate([
            'recommendation' => ['required', Rule::in(array_keys(HrProbationReview::RECOMMENDATIONS))],
            'extend_to' => ['nullable', 'required_if:recommendation,'.HrProbationReview::EXTEND, 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['extend_to.required_if' => 'Choose the new end date of the probation.']);

        return $this->attempt(fn () => $this->probations->recommend($hrProbationReview, $input, $request->user()), $hrProbationReview, 'Your recommendation is sent to HR for approval.');
    }

    public function approve(Request $request, HrProbationReview $hrProbationReview): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $hrProbationReview->loadMissing('user');
        abort_unless($this->access->managesPerson($request->user(), $hrProbationReview->user), 403);
        $input = $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        $done = match ($hrProbationReview->recommendation) {
            HrProbationReview::CONFIRM => 'Approved: the probation is confirmed and '.$hrProbationReview->user->name.' is told.',
            HrProbationReview::EXTEND => 'Approved: the probation now ends on '.$hrProbationReview->extend_to?->format('j M Y').'.',
            default => 'Approved. Now prepare the exit below: "Probation not passed", with the evidence.',
        };
        $response = $this->attempt(fn () => $this->probations->approve($hrProbationReview, $input['note'] ?? null, $request->user()), $hrProbationReview, $done);

        if ($hrProbationReview->status === HrProbationReview::DECIDED && $hrProbationReview->recommendation === HrProbationReview::END) {
            return redirect()->to(route('hr.exits.index', ['member' => $hrProbationReview->user_id, 'kind' => 'probation_failure']).'#terminate')->with('hr_status', $done);
        }

        return $response;
    }

    public function sendBack(Request $request, HrProbationReview $hrProbationReview): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $hrProbationReview->loadMissing('user');
        abort_unless($this->access->managesPerson($request->user(), $hrProbationReview->user), 403);
        $input = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Say why it is sent back.']);

        return $this->attempt(fn () => $this->probations->sendBack($hrProbationReview, $input['note'], $request->user()), $hrProbationReview, 'Sent back to be recommended again.');
    }

    public function saveRule(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'company_id' => ['required', 'integer', 'exists:hr_companies,id'],
            'months' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $company = HrCompany::query()->findOrFail($input['company_id']);

        try {
            $this->rules->save($company, isset($input['months']) ? (int) $input['months'] : null, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.movements.probation.index').'#rules')->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.movements.probation.index').'#rules')->with('hr_status', 'The longest probation for '.$company->name.' is saved.');
    }

    private function attempt(callable $action, HrProbationReview $review, string $done): RedirectResponse
    {
        $to = route('hr.movements.probation.show', $review);

        try {
            $action();
        } catch (LeaveDenied $denied) {
            return redirect()->to($to)->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to($to)->with('hr_status', $done);
    }
}
