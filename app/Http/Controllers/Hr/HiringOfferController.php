<?php

namespace App\Http\Controllers\Hr;

use App\Auth\Role;
use App\Hr\Hiring\HiringAccess;
use App\Hr\Hiring\Offers;
use App\Hr\Hiring\Onboarding;
use App\Hr\Hiring\Referrals;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Http\Controllers\Controller;
use App\Models\HrApplication;
use App\Models\HrOffer;
use App\Models\HrReferralReward;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Offers, the offer letter, the hand-off to onboarding and referral rewards. HR of the requisition's company only; the amounts and the letter only with access to that company's pay. */
class HiringOfferController extends Controller
{
    public function __construct(
        private readonly Offers $offers,
        private readonly Onboarding $onboarding,
        private readonly Referrals $referrals,
        private readonly HiringAccess $access,
    ) {}

    public function store(Request $request, HrApplication $application): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $application->requisition()->firstOrFail());

        $input = $request->validate([
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
            'grade_id' => ['nullable', 'integer', Rule::exists('hr_grades', 'id')],
            'designation' => ['required', 'string', 'max:160'],
            'start_on' => ['required', 'date'],
            'probation_months' => ['required', 'integer', 'between:0,12'],
            'notice_months' => ['nullable', 'integer', 'between:0,12'],
            'basic' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'housing' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'transport' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'other' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ]);

        try {
            $offer = $this->offers->prepare($application, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toApplication($application)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->toApplication($application)->with('hr_status', Offers::needsSecondPerson($offer->range_check)
            ? Offers::secondPersonReason($offer, $this->offers->rangeCheck($offer)).', so someone else in HR, or an administrator, approves it before it is sent.'
            : 'The offer is prepared. Approve it, then issue the letter.');
    }

    public function update(Request $request, HrOffer $offer): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'action' => ['required', Rule::in(['approve', 'send', 'accept', 'decline', 'withdraw'])],
            'body' => ['nullable', 'string', 'max:'.Offers::MAX_LETTER, 'required_if:action,send'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['body.required_if' => 'Write the offer letter before issuing it.']);

        $actor = $request->user();
        $application = $offer->application()->firstOrFail();

        try {
            match ($input['action']) {
                'approve' => $this->offers->approve($offer, $actor),
                'send' => $this->offers->send($offer, (string) $input['body'], $actor),
                'accept' => $this->offers->answer($offer, true, $input['note'] ?? null, $actor),
                'decline' => $this->offers->answer($offer, false, $input['note'] ?? null, $actor),
                'withdraw' => $this->offers->withdraw($offer, $input['note'] ?? null, $actor),
            };
        } catch (LeaveDenied $denied) {
            return $this->toApplication($application)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->toApplication($application)->with('hr_status', match ($input['action']) {
            'approve' => 'The offer is approved. Check the letter and issue it.',
            'send' => 'The offer letter is issued. Download it and send it to the candidate yourself.',
            'accept' => 'Accepted. Start onboarding when you are ready.',
            'decline' => 'The candidate declined the offer.',
            default => 'The offer is withdrawn.',
        });
    }

    public function download(Request $request, HrOffer $offer): Response
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeOffer($request->user(), $offer);
        abort_if($offer->letter_body === null, 404);

        try {
            $this->offers->assertSeesPay($request->user(), $this->offers->companyOf($offer));
        } catch (LeaveDenied $denied) {
            abort(403, $denied->getMessage());
        }

        $offer->load(['application.candidate', 'company']);

        return response($this->offers->pdf($offer), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="offer-'.$offer->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Starts onboarding from the accepted offer. The setup link of a new account is shown to HR once. */
    public function onboard(Request $request, HrApplication $application): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $application->requisition()->firstOrFail());

        $input = $request->validate([
            'role' => ['nullable', Rule::enum(Role::class)],
            'confirm_account' => ['nullable', 'integer'],
        ]);

        try {
            $result = $this->onboarding->start(
                $application,
                isset($input['role']) ? Role::from($input['role']) : null,
                $request->user(),
                isset($input['confirm_account']) ? (int) $input['confirm_account'] : null,
            );
        } catch (LeaveDenied $denied) {
            return $this->toApplication($application, 'onboarding')->with('hr_error', $denied->getMessage())->withInput();
        }

        if ($result['movement'] !== null) {
            $message = $result['user']->name.' already works here, so their file and pay are not changed yet. A '.lcfirst($result['movement']->kindLabel())
                .' from '.$result['movement']->effective_on->format('j M Y').' is waiting on the Movements page: someone else in HR, or an administrator, approves it.'
                .($result['filled'] ? ' The requisition is filled and closed.' : '');

            return $this->toApplication($application, 'onboarding')->with('hr_status', $message);
        }

        $message = 'Onboarding started for '.$result['user']->name.': place, joining date, pay and manager are on the employee file and the checklist is running.'
            .($result['reward'] !== null ? ' A referral reward is recorded for '.$result['reward']->referrer?->name.'.' : '')
            .($result['filled'] ? ' The requisition is filled and closed.' : '');

        return $this->toApplication($application, 'onboarding')
            ->with('hr_status', $message)
            ->with('hiring.setup_url', $result['setup_url']);
    }

    public function referral(Request $request, HrReferralReward $reward): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeRequisition($request->user(), $reward->application()->firstOrFail()->requisition()->firstOrFail());

        $input = $request->validate([
            'status' => ['required', Rule::in(array_keys(HrReferralReward::STATUSES))],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->referrals->update($reward, $input['status'], isset($input['amount']) ? (string) $input['amount'] : null, $input['note'] ?? null, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.hiring.index').'#referrals')->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.hiring.index').'#referrals')->with('hr_status', 'The referral reward is updated.');
    }

    private function toApplication(HrApplication $application, string $anchor = 'offers'): RedirectResponse
    {
        return redirect()->to(route('hr.hiring.applications.show', $application).'#'.$anchor);
    }
}
