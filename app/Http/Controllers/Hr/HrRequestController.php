<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Exits\ExitOverview;
use App\Hr\Helpdesk\RequestCategories;
use App\Hr\Helpdesk\RequestDesk;
use App\Hr\Helpdesk\RequestsOverview;
use App\Hr\Helpdesk\ServiceClock;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Http\Controllers\Controller;
use App\Models\HrRequest;
use App\Models\HrRequestReply;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** HR requests: the page where a person raises and follows their requests, and where HR and IT work their queue. */
class HrRequestController extends Controller
{
    public function __construct(
        private readonly RequestDesk $desk,
        private readonly RequestCategories $categories,
        private readonly ServiceClock $clock,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request, RequestsOverview $requests, ExitOverview $exits): View
    {
        return view('hr.helpdesk.index', $requests->for($request) + ['exit' => $exits->for($request->user()), 'startTab' => null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'category' => ['required', 'string', 'max:60'],
            'subject' => ['required', 'string', 'max:160'],
            'details' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $raised = $this->desk->raise($request->user(), $input);
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.requests.index')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.requests.show', $raised)->with('hr_status', 'Your request is with '.($raised->queue === HrRequest::QUEUE_IT ? 'IT' : 'HR')
            .'. You should have a first reply by '.ServiceClock::moment($raised->first_response_due_at).', and you are told in the bell.');
    }

    public function show(Request $request, HrRequest $hrRequest): View
    {
        $user = $request->user();
        abort_unless($this->desk->canSee($user, $hrRequest), 403);

        $handler = $this->desk->canHandle($user, $hrRequest);
        $hrRequest->load('user:id,name', 'assignee:id,name');

        return view('hr.helpdesk.show', [
            'hrRequest' => $hrRequest,
            'replies' => $hrRequest->replies()->when(! $handler, fn ($query) => $query->where('internal', false))->with('author:id,name')->get(),
            'handler' => $handler,
            'handlers' => $handler ? $this->desk->handlers($hrRequest) : collect(),
            'canReopen' => $this->desk->canReopen($user, $hrRequest),
            'standing' => $this->clock->standing($hrRequest, now()),
        ]);
    }

    public function reply(Request $request, HrRequest $hrRequest): RedirectResponse
    {
        abort_unless($this->desk->canSee($request->user(), $hrRequest), 403);

        $input = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'internal' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in([HrRequest::WAITING, HrRequest::RESOLVED])],
        ]);
        $internal = (bool) ($input['internal'] ?? false);
        $status = $internal || ! $this->desk->canHandle($request->user(), $hrRequest) ? null : ($input['status'] ?? null);

        try {
            $reply = $this->desk->reply($hrRequest, $request->user(), $input['body'], $internal, tell: $status === null);
            if ($status !== null && $status !== $hrRequest->status) {
                $this->desk->setStatus($hrRequest, $request->user(), $status);
            }
        } catch (LeaveDenied $denied) {
            return $this->back($hrRequest)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back($hrRequest)->with('hr_status', $this->replied($reply, $hrRequest));
    }

    public function status(Request $request, HrRequest $hrRequest): RedirectResponse
    {
        abort_unless($this->desk->canSee($request->user(), $hrRequest), 403);

        $input = $request->validate(['status' => ['required', Rule::in(array_keys(HrRequest::STATUSES))]]);

        try {
            $this->desk->setStatus($hrRequest, $request->user(), $input['status']);
        } catch (LeaveDenied $denied) {
            return $this->back($hrRequest)->with('hr_error', $denied->getMessage());
        }

        return $this->back($hrRequest)->with('hr_status', 'The request is now '.lcfirst($hrRequest->statusLabel()).' and '.($hrRequest->user?->name ?? 'the person').' is told.');
    }

    public function assign(Request $request, HrRequest $hrRequest): RedirectResponse
    {
        abort_unless($this->desk->canSee($request->user(), $hrRequest), 403);

        $input = $request->validate(['assignee' => ['nullable', 'integer']]);
        $assignee = empty($input['assignee']) ? null : User::query()->findOrFail((int) $input['assignee']);

        try {
            $this->desk->assign($hrRequest, $request->user(), $assignee);
        } catch (LeaveDenied $denied) {
            return $this->back($hrRequest)->with('hr_error', $denied->getMessage());
        }

        return $this->back($hrRequest)->with('hr_status', match (true) {
            $assignee === null => 'Nobody is assigned to the request now.',
            $assignee->id === $request->user()->id => 'The request is yours.',
            default => 'The request is given to '.$assignee->name.', who is told in the bell.',
        });
    }

    public function reopen(Request $request, HrRequest $hrRequest): RedirectResponse
    {
        abort_unless($this->desk->canSee($request->user(), $hrRequest), 403);

        try {
            $this->desk->reopen($hrRequest, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back($hrRequest)->with('hr_error', $denied->getMessage());
        }

        return $this->back($hrRequest)->with('hr_status', 'The request is open again. Add a reply to say what is still not sorted.');
    }

    /** Group HR keeps the categories: who handles each and how long a first reply and a resolution may take. */
    public function saveCategories(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'categories' => ['required', 'array', 'max:60'],
            'categories.*.key' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'categories.*.label' => ['nullable', 'string', 'max:80'],
            'categories.*.handler' => ['nullable', Rule::in([HrRequest::QUEUE_HR, HrRequest::QUEUE_IT])],
            'categories.*.response_hours' => ['nullable', 'integer', 'min:1', 'max:200'],
            'categories.*.resolution_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'categories.*.confidential' => ['nullable', 'boolean'],
        ]);

        try {
            $saved = $this->categories->save(array_values($input['categories']), $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.requests.index').'#categories')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->to(route('hr.requests.index').'#categories')
            ->with('hr_status', count($saved).' categories saved. Requests already raised keep the targets they were raised with.');
    }

    private function replied(HrRequestReply $reply, HrRequest $hrRequest): string
    {
        if ($reply->internal) {
            return 'Internal note added. '.($hrRequest->user?->name ?? 'The person').' does not see it.';
        }

        return $hrRequest->status === HrRequest::RESOLVED ? 'Reply sent and the request is resolved.' : 'Reply sent.';
    }

    private function back(HrRequest $hrRequest): RedirectResponse
    {
        return redirect()->route('hr.requests.show', $hrRequest);
    }
}
