<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Rewards\CompReviews;
use App\Hr\Rewards\CsvSheet;
use App\Hr\Rewards\MeritMatrix;
use App\Http\Controllers\Controller;
use App\Models\HrCompReview;
use App\Models\HrCompReviewLine;
use Illuminate\Auth\Access\AuthorizationException;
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
 * The compensation review: HR opens, calibrates and, with a second person, finalises it; a manager sees and adjusts
 * the lines of their direct reports while it is open. Every page showing other people's pay is noted in the audit log
 * once, with how many people it showed.
 */
class CompReviewController extends Controller
{
    public function __construct(
        private readonly CompReviews $reviews,
        private readonly HrAccess $access,
        private readonly Organisation $organisation,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $review = $this->reviews->open($this->rulesInput($request, withYear: true), $request->user());

        return redirect()->route('hr.rewards.reviews.show', $review)->with('hr_status', $review->name.' is open with '.$review->lines()->count().' people. Their managers are told in the bell.');
    }

    public function show(Request $request, HrCompReview $review): View
    {
        $this->reviews->authorizeReview($review, $request->user());

        $lines = $review->lines()->with(['user:id,name,email', 'manager:id,name', 'newGrade:id,code,name'])->get()
            ->sortBy(fn (HrCompReviewLine $line): string => (string) $line->user?->name)->values();
        $this->reviews->noteListViewed($review, $request->user(), 'everyone in the review', $lines->count());

        return view('hr.rewards.review', [
            'review' => $review->load(['preparer:id,name', 'finaliser:id,name']),
            'lines' => $lines,
            'budget' => $this->reviews->budget($review, $lines),
            'grades' => $this->organisation->grades()->values(),
            'viewer' => $request->user(),
            'checked' => null,
            'token' => null,
        ]);
    }

    public function update(Request $request, HrCompReview $review): RedirectResponse
    {
        $this->reviews->authorizeReview($review, $request->user());

        try {
            $this->reviews->updateRules($review, $this->rulesInput($request, withYear: false), $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.rewards.reviews.show', $review).'#rules')->with('hr_status', 'The rules are saved and every proposal is worked out again.');
    }

    public function calibrate(Request $request, HrCompReviewLine $line): RedirectResponse
    {
        $this->reviews->authorizeReview($line->review()->firstOrFail(), $request->user());

        $input = $request->validate([
            'rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'correction_pct' => ['nullable', 'numeric', 'min:-50', 'max:50'],
            'promoted' => ['nullable', 'boolean'],
            'new_grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'hr_adjust_pct' => ['nullable', 'numeric', 'min:-50', 'max:50'],
            'hr_reason' => ['nullable', 'string', 'max:300'],
        ]);
        $input['promoted'] = (bool) ($input['promoted'] ?? false);

        try {
            $this->reviews->calibrate($line, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.rewards.reviews.show', $line->comp_review_id).'#line-'.$line->id)->with('hr_status', 'The proposal is saved.');
    }

    /** A manager's view of the open review: their direct reports only, never bank details. */
    public function team(Request $request, HrCompReview $review): View
    {
        $viewer = $request->user();
        $lines = $this->reviews->teamLines($review, $viewer);

        abort_if($lines->isEmpty() && ! $this->access->manages($viewer), 403);

        if ($lines->isNotEmpty()) {
            $this->reviews->noteListViewed($review, $viewer, 'direct reports of '.$viewer->id, $lines->count());
        }

        return view('hr.rewards.review-team', ['review' => $review, 'lines' => $lines, 'today' => LeaveDesk::today()]);
    }

    public function adjust(Request $request, HrCompReviewLine $line): RedirectResponse
    {
        $input = $request->validate([
            'points' => ['required', 'numeric', 'min:-50', 'max:50'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $this->reviews->adjustAsManager($line, (float) $input['points'], $input['reason'] ?? null, $request->user());
        } catch (AuthorizationException) {
            abort(403);
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.rewards.reviews.team', $line->comp_review_id).'#line-'.$line->id)->with('hr_status', 'Your adjustment for '.$line->user?->name.' is saved.');
    }

    public function download(Request $request, HrCompReview $review): StreamedResponse
    {
        $this->reviews->authorizeReview($review, $request->user());

        $lines = $review->lines()->with(['user:id,name,email', 'newGrade:id,code'])->get()->sortBy(fn (HrCompReviewLine $line): string => (string) $line->user?->name)->values();
        $this->reviews->noteListViewed($review, $request->user(), 'review file download', $lines->count());
        $csv = $this->reviews->csv($lines);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'compensation-review-'.$review->year.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /** Step 1 of an edited review file: checks it and saves nothing. */
    public function check(Request $request, HrCompReview $review): View|RedirectResponse
    {
        $this->reviews->authorizeReview($review, $request->user());

        $request->validate(['file' => ['required', 'file', 'max:2048', 'extensions:csv,txt']], [
            'file.extensions' => 'Upload a CSV file. In Excel, use Save as and choose CSV UTF-8.',
        ]);

        try {
            $rows = CsvSheet::read((string) $request->file('file')->get(), CompReviews::COLUMNS, ['email']);
            $checked = $this->reviews->check($review, $rows, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.rewards.reviews.show', $review).'#upload')->with('hr_error', $denied->getMessage());
        }

        $token = null;

        if ($checked['changes'] !== []) {
            $token = Str::random(40);
            Cache::put($this->cacheKey($request, $token), Crypt::encryptString((string) json_encode(['review' => $review->id, 'rows' => $rows])), now()->addMinutes(RewardsController::CHECKED_FILE_MINUTES));
        }

        $lines = $review->lines()->with(['user:id,name,email', 'manager:id,name', 'newGrade:id,code,name'])->get()->sortBy(fn (HrCompReviewLine $line): string => (string) $line->user?->name)->values();
        $this->reviews->noteListViewed($review, $request->user(), 'everyone in the review', $lines->count());

        return view('hr.rewards.review', [
            'review' => $review->load(['preparer:id,name', 'finaliser:id,name']),
            'lines' => $lines,
            'budget' => $this->reviews->budget($review, $lines),
            'grades' => $this->organisation->grades()->values(),
            'viewer' => $request->user(),
            'checked' => $checked,
            'token' => $token,
        ]);
    }

    /** Step 2: checks the held file again and saves the rows without problems. */
    public function apply(Request $request, HrCompReview $review): RedirectResponse
    {
        $this->reviews->authorizeReview($review, $request->user());

        $input = $request->validate(['token' => ['required', 'string', 'size:40', 'alpha_num']]);
        $kept = Cache::pull($this->cacheKey($request, $input['token']));
        $file = is_string($kept) ? json_decode(Crypt::decryptString($kept), true) : null;
        $back = redirect()->to(route('hr.rewards.reviews.show', $review).'#upload');

        if (! is_array($file) || (int) $file['review'] !== $review->id) {
            return $back->with('hr_error', 'The checked file is no longer held: it is kept for '.RewardsController::CHECKED_FILE_MINUTES.' minutes and applied once. Upload it again.');
        }

        try {
            $result = $this->reviews->apply($review, $file['rows'], $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage());
        }

        $saved = count($result['changes']);

        return $back->with('hr_status', $saved.' '.($saved === 1 ? 'proposal' : 'proposals').' saved from the file.'.($result['errors'] !== [] ? ' Rows with a problem were left out.' : ''));
    }

    public function finalise(Request $request, HrCompReview $review): RedirectResponse
    {
        try {
            $result = $this->reviews->finalise($review, $request->user());
        } catch (LeaveDenied $denied) {
            return back()->with('hr_error', $denied->getMessage());
        }

        $message = $review->name.' is finalised. '.$result['changed'].' pay '.($result['changed'] === 1 ? 'change is' : 'changes are').' approved in Movements from '.$review->effective_on->format('j M Y').'.';

        if ($result['waiting'] !== []) {
            $message .= ' Waiting in Movements for a third person, because they are about you or the person who opened the review: '.implode(', ', $result['waiting']).'.';
        }

        if ($result['skipped'] !== []) {
            $message .= ' Not changed: '.implode(' ', $result['skipped']);
        }

        return redirect()->route('hr.rewards.reviews.show', $review)->with('hr_status', $message);
    }

    /** @return array<string, mixed> */
    private function rulesInput(Request $request, bool $withYear): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'effective_on' => ['required', 'date'],
            'basis' => ['required', Rule::in(array_keys(HrCompReview::BASES))],
            'inflation_pct' => ['required', 'numeric', 'min:0', 'max:50'],
            'inflation_by_country' => ['nullable', 'array', 'max:30'],
            'inflation_by_country.*.country' => ['nullable', 'string', 'size:2', 'alpha'],
            'inflation_by_country.*.pct' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'matrix' => ['nullable', 'array'],
            'matrix.*.*' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'promotion_pct' => ['required', 'numeric', 'min:0', 'max:50'],
            'budget_pct' => ['required', 'numeric', 'min:0', 'max:50'],
            'manager_points' => ['required', 'numeric', 'min:0', 'max:10'],
        ];

        if ($withYear) {
            $rules['year'] = ['required', 'integer', 'min:2000', 'max:2100'];
            $rules['company_id'] = ['nullable', 'integer', Rule::exists('hr_companies', 'id')];
        }

        $input = $request->validate($rules);
        $input['matrix'] ??= MeritMatrix::DEFAULT;

        return $input;
    }

    private function cacheKey(Request $request, string $token): string
    {
        return 'hr-rewards-review:'.$request->user()->id.':'.$token;
    }
}
