<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Links\LinkPayloads;
use App\Hr\Links\LinkTransfers;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrCompany;
use App\Models\HrLinkTransfer;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Transfers of a person between linked installs (App\Hr\Links\LinkTransfers). HR sees and starts the transfers of the
 * people it looks after and approves those another HR person started; HR for the whole group also sees the transfers
 * coming in and accepts or declines them. Accepting shows the new person's one-time setup link once.
 */
class LinkTransfersController extends Controller
{
    public function __construct(
        private readonly LinkTransfers $transfers,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $actor = $this->authorizeHr($request);
        $managed = $this->access->managed($actor);
        $outgoing = $managed->constrainByUser(HrLinkTransfer::query()->where('direction', HrLinkTransfer::OUTGOING))
            ->with(['person:id,name', 'creator:id,name'])->latest('id')->limit(100)->get();
        $whole = $this->access->managesGroup($actor);

        return view('hr.links.transfers', [
            'outgoing' => $outgoing,
            'incoming' => $whole ? HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->latest('id')->limit(100)->get() : collect(),
            'relayed' => $whole ? HrLinkTransfer::query()->where('direction', HrLinkTransfer::RELAY)->latest('id')->limit(50)->get() : collect(),
            'whole' => $whole,
            'destinations' => $this->transfers->destinations(),
            'people' => $managed->constrainUsers(User::query()->where('is_active', true)
                ->where(fn ($people) => $people->whereNull('role')->orWhereNotIn('role', LinkPayloads::machineRoles()))
                ->whereDoesntHave('employeeProfile', fn ($profile) => $profile->whereNotNull('left_on')))
                ->whereKeyNot($actor->id)->orderBy('name')->limit(3000)->get(['id', 'name']),
            'actor' => $actor,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->authorizeHr($request);
        $input = $request->validate([
            'person_id' => ['required', 'integer'],
            'destination' => ['required', 'string', 'max:80'],
            'effective_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $person = User::query()->findOrFail((int) $input['person_id']);
        $this->attempt(fn () => $this->transfers->start($person, $input['destination'], $input['effective_on'], $actor), 'person_id');

        return redirect()->route('hr.links.transfers.index')->with('hr_status', 'The transfer of '.$person->name.' is waiting for a second person in HR to approve it. Nothing is sent until then.');
    }

    public function approve(Request $request, HrLinkTransfer $transfer): RedirectResponse
    {
        $actor = $this->authorizeHr($request);
        $this->attempt(fn () => $this->transfers->approve($transfer, $actor), 'transfer');

        return redirect()->route('hr.links.transfers.index')->with('hr_status', 'Approved. The transfer of '.$transfer->person_name.' is on its way to '.$transfer->destination_name.'.');
    }

    public function cancel(Request $request, HrLinkTransfer $transfer): RedirectResponse
    {
        $actor = $this->authorizeHr($request);
        $this->attempt(fn () => $this->transfers->cancel($transfer, $actor), 'transfer');

        return redirect()->route('hr.links.transfers.index')->with('hr_status', 'The transfer was cancelled. Nothing was sent.');
    }

    public function show(Request $request, HrLinkTransfer $transfer): View
    {
        $actor = $this->authorizeHr($request);
        abort_unless($transfer->direction === HrLinkTransfer::INCOMING && $this->access->managesGroup($actor), 404);

        return $this->page($transfer);
    }

    public function accept(Request $request, HrLinkTransfer $transfer): Response|RedirectResponse
    {
        $actor = $this->authorizeHr($request);
        abort_unless($transfer->direction === HrLinkTransfer::INCOMING, 404);
        $input = $request->validate([
            'company_id' => ['required', 'integer', 'exists:hr_companies,id'],
            'department_id' => ['nullable', 'integer'],
            'reports_to_id' => ['nullable', 'integer'],
        ]);

        $setupUrl = $this->attempt(fn (): ?string => $this->transfers->accept($transfer, [
            'company_id' => (int) $input['company_id'],
            'department_id' => isset($input['department_id']) ? (int) $input['department_id'] : null,
            'reports_to_id' => isset($input['reports_to_id']) ? (int) $input['reports_to_id'] : null,
        ], $actor), 'transfer');

        if ($setupUrl === null) {
            return redirect()->route('hr.links.transfers.show', $transfer)->with('hr_status', 'This transfer was already accepted. Nothing more was created.');
        }

        return response($this->page($transfer->fresh(), $setupUrl))->header('Cache-Control', 'no-store, private');
    }

    public function decline(Request $request, HrLinkTransfer $transfer): RedirectResponse
    {
        $actor = $this->authorizeHr($request);
        abort_unless($transfer->direction === HrLinkTransfer::INCOMING, 404);
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->attempt(fn () => $this->transfers->decline($transfer, $input['reason'], $actor), 'reason');

        return redirect()->route('hr.links.transfers.index')->with('hr_status', 'Declined. The sending install is told, with your reason.');
    }

    private function page(HrLinkTransfer $transfer, ?string $setupUrl = null): View
    {
        return view('hr.links.transfer', [
            'transfer' => $transfer,
            'setupUrl' => $setupUrl,
            'companies' => HrCompany::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'kind']),
            'departments' => Department::query()->active()->orderBy('name')->get(['id', 'name']),
            'managers' => User::query()->where('is_active', true)->where(fn ($people) => $people->whereNull('role')->orWhereNotIn('role', LinkPayloads::machineRoles()))->orderBy('name')->limit(3000)->get(['id', 'name']),
            'createdUser' => $transfer->created_user_id === null ? null : User::query()->find($transfer->created_user_id, ['id', 'name']),
        ]);
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $change
     * @return TResult
     */
    private function attempt(callable $change, string $field): mixed
    {
        try {
            return $change();
        } catch (LeaveDenied $refused) {
            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }
    }

    private function authorizeHr(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        Gate::forUser($user)->authorize(HrAccess::PERMISSION);

        return $user;
    }
}
