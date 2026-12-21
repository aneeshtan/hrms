<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Approvals\ManagerStep;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Travel\ExpenseClaims;
use App\Hr\Travel\TravelPolicy;
use App\Hr\Travel\TravelRequests;
use App\Http\Controllers\Controller;
use App\Models\HrExpenseClaim;
use App\Models\HrTravelBand;
use App\Models\HrTravelRequest;
use App\Models\User;
use App\Support\IsoCodes;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Travel & expenses: a person's own trips and claims; the trips and claims waiting for a manager or a department head;
 * and, for HR, the travel desk for the people they look after. The travel policy (zones, bands and rates) applies to
 * the whole group and is kept by group HR.
 */
class TravelController extends Controller
{
    public function __construct(
        private readonly TravelRequests $trips,
        private readonly TravelPolicy $policy,
        private readonly HrAccess $access,
        private readonly ExpenseClaims $claims,
    ) {}

    public function index(Request $request, ManagerStep $managerStep): View
    {
        $user = $request->user();
        $managesHr = $this->access->manages($user);
        $withPerson = ['user:id,name,reports_to_id,department_id', 'user.employeeProfile', 'zone:id,name'];

        $mine = HrTravelRequest::query()->where('user_id', $user->id)->with($withPerson)->latest('starts_on')->latest('id')->limit(30)->get();
        $waiting = $this->trips->waitingFor($user);
        $team = HrTravelRequest::query()->where('user_id', '!=', $user->id)->where('status', '!=', HrTravelRequest::DRAFT)
            ->whereHas('user', fn (Builder $query) => $query->where('reports_to_id', $user->id))
            ->with($withPerson)->latest('starts_on')->limit(30)->get();

        $scope = $this->access->managed($user);
        $managers = $managerStep->managerIdsFor($user);
        $escalated = $managerStep->escalatedIds($user, ManagerStep::CLAIM);
        $claimsWaiting = HrExpenseClaim::query()->where('user_id', '!=', $user->id)
            ->where(function (Builder $query) use ($user, $managesHr, $scope, $managers, $escalated): void {
                $query->where(fn (Builder $q) => $q->where('status', HrExpenseClaim::WAITING_MANAGER)
                    ->when(! $scope->isAll(), fn (Builder $q) => $q->where(fn (Builder $reach) => $reach
                        ->whereHas('user', fn (Builder $u) => $u->whereIn('reports_to_id', $managers))
                        ->when($escalated !== [], fn (Builder $or) => $or->orWhereIn('id', $escalated))
                        ->when($managesHr, fn (Builder $hr) => $hr->orWhere(fn (Builder $covered) => $scope->constrainByUser($covered, 'user_id'))))));

                if ($managesHr) {
                    // A claim this person approved in place of the manager waits for someone else in HR, not for them.
                    $query->orWhere(fn (Builder $q) => $scope->constrainByUser($q->where('status', HrExpenseClaim::WAITING_HR)
                        ->where(fn (Builder $step) => $step->whereNull('manager_approved_by')->orWhere('manager_approved_by', '!=', $user->id)), 'user_id'));
                }
            })
            ->with('user:id,name', 'user.employeeProfile', 'lines')->orderBy('submitted_at')->limit(100)->get();

        $data = [
            'managesHr' => $managesHr,
            'managesGroup' => $this->access->managesGroup($user),
            'mine' => $mine,
            'tripClaims' => $this->myClaims($user)->whereNotNull('hr_travel_request_id')->get(),
            'otherClaims' => $this->myClaims($user)->whereNull('hr_travel_request_id')->get(),
            'conversion' => $this->claims->conversion($this->claims->localCurrency($user)),
            'claimAmount' => $this->claimAmount(...),
            'completedTrips' => $mine->where('status', HrTravelRequest::COMPLETED)->values(),
            'waiting' => $waiting,
            'team' => $team,
            'claimsWaiting' => $claimsWaiting,
            'classes' => HrTravelBand::CLASSES,
            'earliestNormal' => $this->trips->earliestNormalDeparture($user),
            'leadDays' => $this->policy->leadWorkingDays(),
            'countries' => IsoCodes::countries(),
            'dueDays' => ExpenseClaims::DUE_DAYS,
            'today' => LeaveDesk::today(),
        ];

        $shown = $mine->concat($waiting)->concat($team);

        if ($managesHr) {
            $data['toBook'] = $scope->constrainByUser(HrTravelRequest::query()->where('status', HrTravelRequest::APPROVED)->where('user_id', '!=', $user->id), 'user_id')
                ->with($withPerson)->orderBy('starts_on')->limit(100)->get();
            $data['allTrips'] = $scope->constrainByUser(HrTravelRequest::query()->where('status', '!=', HrTravelRequest::DRAFT), 'user_id')
                ->with([...$withPerson, 'booker:id,name'])->latest('starts_on')->latest('id')
                ->paginate(50, ['*'], 'trips')->withQueryString()->fragment('travel-desk');
            $data['allClaims'] = $scope->constrainByUser(HrExpenseClaim::query()->where('status', '!=', HrExpenseClaim::DRAFT), 'user_id')
                ->with('user:id,name')->latest('id')
                ->paginate(50, ['*'], 'claims')->withQueryString()->fragment('travel-desk');
            $data['zones'] = $this->policy->zones();
            $data['bands'] = $this->policy->bands();
            $data['rate'] = $this->policy->rate(...);
            $shown = $shown->concat($data['toBook'])->concat($data['allTrips']->getCollection());
        }

        $data['active'] = $this->active($request, $mine, $data['tripClaims']->concat($data['otherClaims']));
        $data['entitlements'] = $shown->unique('id')->mapWithKeys(fn (HrTravelRequest $trip): array => [$trip->id => $this->policy->entitlement($trip)])->all();

        return view('hr.travel.index', $data);
    }

    /** How many trips and claims in progress show on one page of the In progress tab. */
    public const ACTIVE_PER_PAGE = 10;

    /**
     * The person's trips and claims still in progress, most recently changed first, one page at a time: a trip not yet
     * finished, and a claim not yet paid or declined.
     *
     * @param  Collection<int, HrTravelRequest>  $trips
     * @param  Collection<int, HrExpenseClaim>  $claims
     * @return LengthAwarePaginator<int, HrTravelRequest|HrExpenseClaim>
     */
    private function active(Request $request, Collection $trips, Collection $claims): LengthAwarePaginator
    {
        $items = $trips->filter(fn (HrTravelRequest $trip): bool => in_array($trip->status, [...HrTravelRequest::OPEN, HrTravelRequest::BOOKED], true))
            ->concat($claims->filter(fn (HrExpenseClaim $claim): bool => in_array($claim->status, [HrExpenseClaim::DRAFT, HrExpenseClaim::WAITING_MANAGER, HrExpenseClaim::WAITING_HR], true)
                || ($claim->status === HrExpenseClaim::APPROVED && $claim->payment_method === null)))
            ->sortByDesc(fn (HrTravelRequest|HrExpenseClaim $item): string => (string) $item->updated_at)
            ->values();
        $page = max(1, (int) $request->query('page', 1));

        return new LengthAwarePaginator($items->forPage($page, self::ACTIVE_PER_PAGE)->values(), $items->count(), self::ACTIVE_PER_PAGE, $page, [
            'path' => route('hr.travel.index'),
            'fragment' => 'in-progress',
        ]);
    }

    /** @return Builder<HrExpenseClaim> */
    private function myClaims(User $user): Builder
    {
        return HrExpenseClaim::query()->where('user_id', $user->id)->with('user.employeeProfile', 'lines')->latest('id')->limit(30);
    }

    /** What a claim comes to in its own currency, for a list; a dash while it is empty or a rate is missing. */
    private function claimAmount(HrExpenseClaim $claim): string
    {
        $total = $claim->status === HrExpenseClaim::APPROVED ? (float) $claim->total : $this->claims->convertedTotal($claim);

        return $claim->lines->isEmpty() || $total === null ? '—' : $this->claims->currencyOf($claim).' '.number_format($total, 2);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['country' => strtoupper(trim((string) $request->input('country')))]);
        $input = $request->validate([
            'purpose' => ['required', 'string', 'max:300'],
            'city' => ['required', 'string', 'max:80'],
            'country' => ['required', 'string', Rule::in(array_keys(IsoCodes::countries()))],
            'starts_on' => ['required', 'date', 'after:'.LeaveDesk::today()->toDateString()],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'travel_class' => ['required', Rule::in(array_keys(HrTravelBand::CLASSES))],
            'flight_hours' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'hotel_nights' => ['nullable', 'integer', 'min:0', 'max:365'],
            'advance_requested' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'advance_currency' => ['nullable', 'string', Rule::in(ExpenseClaims::currencies($this->claims->localCurrency($request->user())))],
            'notes' => ['nullable', 'string', 'max:1000'],
            'urgent_reason' => ['nullable', 'string', 'max:300'],
            'action' => ['required', Rule::in(['draft', 'submit'])],
        ], [
            'country.regex' => 'Give the country as its two-letter code, such as GB or IN.',
            'starts_on.after' => 'The trip must start after today.',
        ]);

        return $this->attempt(function () use ($request, $input): string {
            $trip = $this->trips->raise($request->user(), $input, $input['action'] === 'submit');

            return $trip->status === HrTravelRequest::DRAFT
                ? 'The trip is saved as a draft. Submit it when it is ready.'
                : 'The trip is with your manager'.($this->trips->needsHead($trip) ? ', then your department head,' : '').' and then the travel desk.'.($trip->is_urgent ? ' It is flagged as urgent.' : '');
        }, 'in-progress', 'ask-trip');
    }

    public function submit(Request $request, HrTravelRequest $trip): RedirectResponse
    {
        abort_unless($trip->user_id === $request->user()->id, 403);

        $input = $request->validate(['urgent_reason' => ['nullable', 'string', 'max:300']]);

        return $this->attempt(function () use ($request, $trip, $input): string {
            $this->trips->submit($trip, $request->user(), $input['urgent_reason'] ?? null);

            return 'The trip is submitted.'.($trip->is_urgent ? ' It is flagged as urgent.' : '');
        }, 'in-progress');
    }

    public function approve(Request $request, HrTravelRequest $trip): RedirectResponse
    {
        abort_unless($this->trips->canDecide($request->user(), $trip), 403);

        $input = $request->validate(['confirm_class' => ['nullable', 'boolean']]);

        return $this->attempt(function () use ($request, $trip, $input): string {
            $this->trips->approve($trip, $request->user(), (bool) ($input['confirm_class'] ?? false));

            return $trip->status === HrTravelRequest::WAITING_HEAD
                ? 'Approved. The trip goes to the department head next.'
                : 'Approved. The travel desk books it next.';
        }, 'to-approve');
    }

    public function decline(Request $request, HrTravelRequest $trip): RedirectResponse
    {
        abort_unless($this->trips->canDecide($request->user(), $trip), 403);

        $input = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Say why the trip is declined.']);

        return $this->attempt(function () use ($request, $trip, $input): string {
            $this->trips->decline($trip, $request->user(), $input['note']);

            return 'The trip is declined and '.$trip->user?->name.' is told.';
        }, 'to-approve');
    }

    public function book(Request $request, HrTravelRequest $trip): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->authorizeTraveller($request->user(), $trip);

        $input = $request->validate([
            'flight_reference' => ['nullable', 'string', 'max:300'],
            'hotel_reference' => ['nullable', 'string', 'max:300'],
            'advance_paid' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
        ]);

        return $this->attempt(function () use ($request, $trip, $input): string {
            $this->trips->book($trip, $request->user(), $input['flight_reference'] ?? null, $input['hotel_reference'] ?? null, $input['advance_paid'] ?? null);

            return 'The trip is booked and '.$trip->user?->name.' is told.';
        }, 'travel-desk');
    }

    public function complete(Request $request, HrTravelRequest $trip): RedirectResponse
    {
        abort_unless($trip->user_id === $request->user()->id || ($trip->user !== null && $this->access->managesPerson($request->user(), $trip->user)), 403);

        return $this->attempt(function () use ($request, $trip): string {
            $this->trips->complete($trip, $request->user());

            return 'The trip is marked as completed. Claim its expenses within '.ExpenseClaims::DUE_DAYS.' days of the return.';
        }, $trip->user_id === $request->user()->id ? 'my-trips' : 'travel-desk');
    }

    public function cancel(Request $request, HrTravelRequest $trip): RedirectResponse
    {
        abort_unless($trip->user_id === $request->user()->id || ($trip->user !== null && $this->access->managesPerson($request->user(), $trip->user)), 403);

        return $this->attempt(function () use ($request, $trip): string {
            $this->trips->cancel($trip, $request->user());

            return 'The trip is cancelled.';
        }, $trip->user_id === $request->user()->id ? 'my-trips' : 'travel-desk');
    }

    public function savePolicy(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'zones' => ['array'],
            'zones.*.name' => ['nullable', 'string', 'max:80'],
            'zones.*.countries' => ['nullable', 'string', 'max:600'],
            'zones.*.secondment_daily_rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'zones.*.remove' => ['nullable', 'boolean'],
            'bands' => ['array'],
            'bands.*.name' => ['nullable', 'string', 'max:40'],
            'bands.*.grades' => ['nullable', 'string', 'max:200'],
            'bands.*.short_flight_class' => ['nullable', Rule::in(array_keys(HrTravelBand::CLASSES))],
            'bands.*.long_flight_class' => ['nullable', Rule::in(array_keys(HrTravelBand::CLASSES))],
            'bands.*.long_flight_hours' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'bands.*.remove' => ['nullable', 'boolean'],
            'rates' => ['array'],
            'rates.*.*.per_diem' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'rates.*.*.hotel_cap' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'lead_working_days' => ['nullable', 'integer', 'min:0', 'max:'.TravelPolicy::MAX_LEAD_DAYS],
        ]);

        return $this->attempt(function () use ($request, $input): string {
            $this->policy->save($input['zones'] ?? [], $input['bands'] ?? [], $input['rates'] ?? [], $request->user());

            if (isset($input['lead_working_days'])) {
                $this->policy->saveLeadWorkingDays((int) $input['lead_working_days'], $request->user());
            }

            return 'The travel policy is saved.';
        }, 'policy');
    }

    /** Refuses HR who do not look after the traveller. */
    private function authorizeTraveller(User $actor, HrTravelRequest $trip): void
    {
        abort_if($trip->user === null, 404);
        $this->access->authorizePerson($actor, $trip->user);
    }

    /** Runs an action and goes back to the page, with what happened or why it was refused. */
    private function attempt(Closure $action, string $anchor, ?string $failedAnchor = null): RedirectResponse
    {
        try {
            $message = $action();
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.travel.index').'#'.($failedAnchor ?? $anchor))->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.travel.index').'#'.$anchor)->with('hr_status', $message);
    }
}
