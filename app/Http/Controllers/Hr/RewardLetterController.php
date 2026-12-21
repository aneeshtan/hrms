<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Pay;
use App\Hr\Payroll\PayAccess;
use App\Hr\Rewards\Bonuses;
use App\Hr\Rewards\CompReviews;
use App\Hr\Rewards\PayPosition;
use App\Hr\Rewards\RewardLetters;
use App\Http\Controllers\Controller;
use App\Models\HrBonusRun;
use App\Models\HrCompReview;
use App\Models\HrRewardLetter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Increment, promotion and bonus letters: templates by country, drafts, issuing by a second person and the PDF. */
class RewardLetterController extends Controller
{
    public function __construct(
        private readonly RewardLetters $letters,
        private readonly PayAccess $payAccess,
    ) {}

    public function index(Request $request, PayPosition $position, CompReviews $reviews, Bonuses $bonuses): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $viewer = $request->user();
        $this->payAccess->authorizeAny($viewer);
        $scope = $this->payAccess->scope($viewer);

        $drafts = $scope->constrainByUser(HrRewardLetter::query())->where('status', HrRewardLetter::DRAFT)
            ->with(['user:id,name', 'preparer:id,name'])->orderBy('id')->paginate(50, ['*'], 'drafts')->withQueryString();

        if ($drafts->isNotEmpty()) {
            $position->noteListViewed($viewer, 'draft reward letters', $drafts->total(), ['reward letters']);
        }

        return view('hr.rewards.letters', [
            'templates' => $this->letters->templates(),
            'drafts' => $drafts,
            'issued' => $scope->constrainByUser(HrRewardLetter::query())->where('status', HrRewardLetter::ISSUED)->with(['user:id,name', 'issuer:id,name'])
                ->orderByDesc('issued_at')->orderByDesc('id')->paginate(50, ['id', 'user_id', 'kind', 'reference', 'issued_by', 'issued_at', 'status'], 'issued')->withQueryString(),
            'reviews' => $reviews->reviewsFor($viewer)->filter(fn (HrCompReview $review): bool => $review->isFinalised())->values(),
            'runs' => $bonuses->runsFor($viewer)->filter(fn (HrBonusRun $run): bool => $run->isApproved())->values(),
            'viewer' => $request->user(),
            'country' => strtoupper((string) $request->query('country', RewardLetters::DEFAULT_COUNTRY)),
        ]);
    }

    public function saveTemplates(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'country' => ['required', 'string', 'max:7', 'regex:/^(default|[A-Za-z]{2})$/'],
            'parts' => ['required', 'array'],
            'parts.*' => ['nullable', 'string', 'max:5000'],
        ], ['country.regex' => 'Use a two-letter country code, or leave it as default.']);

        $this->letters->saveTemplates($input['country'], $input['parts'], $request->user());

        return redirect()->to(route('hr.rewards.letters.index', ['country' => $input['country']]).'#templates')->with('hr_status', 'The letter templates are saved.');
    }

    public function prepare(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate(['source' => ['required', 'string', 'regex:/^(review|bonus):\d+$/']]);
        [$kind, $id] = explode(':', $input['source']);
        $source = $kind === 'review' ? HrCompReview::query()->findOrFail((int) $id) : HrBonusRun::query()->findOrFail((int) $id);

        try {
            $made = $this->letters->prepare($source, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.rewards.letters.index').'#drafts')->with('hr_status', $made.' '.($made === 1 ? 'letter is' : 'letters are').' drafted. Someone else in HR, or an administrator, issues them.');
    }

    public function update(Request $request, HrRewardLetter $letter): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'action' => ['required', Rule::in(['save', 'issue'])],
            'body' => ['nullable', 'string', 'max:10000', 'required_if:action,save'],
        ]);

        try {
            $input['action'] === 'save'
                ? $this->letters->edit($letter, (string) $input['body'], $request->user())
                : $this->letters->issue($letter, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.rewards.letters.index').'#letter-'.$letter->id)->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.rewards.letters.index').'#drafts')->with('hr_status', $input['action'] === 'save'
            ? 'The letter is saved. Someone other than you issues it.'
            : 'Letter '.$letter->reference.' is issued and '.$letter->user?->name.' is told.');
    }

    public function issueAll(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $result = $this->letters->issueAll($request->user());

        return redirect()->to(route('hr.rewards.letters.index').'#drafts')->with('hr_status', $result['issued'].' '.($result['issued'] === 1 ? 'letter' : 'letters').' issued.'
            .($result['refused'] !== [] ? ' Not issued: '.implode(' ', $result['refused']) : ''));
    }

    public function download(Request $request, HrRewardLetter $letter, Pay $pay): Response
    {
        abort_unless($this->letters->canDownload($request->user(), $letter), 403);
        $pay->noteViewed($request->user(), $letter->user()->firstOrFail(), ['reward letter']);

        return response($this->letters->pdf($letter->load('user:id,name', 'issuer:id,name')), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$letter->reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
