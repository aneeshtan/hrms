<?php

namespace App\Hr\Helpdesk;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\WorkingCalendar;
use App\Models\HrRequest;
use App\Models\HrRequestReply;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The HR request queue. A person raises a request under a category; the category sends it to HR (the people holding
 * Manage HR) or to IT (the system administrators). Only the person and the handlers of that queue ever see it: a
 * reporting manager does not. A handler never handles a request they raised themselves.
 *
 * A request for HR, and every confidential one, belongs to the HR people who look after the person who raised it
 * (their company, branch or country HR, or group HR): only they see it, are told about it and can be given it. The
 * request carries no company of its own; it follows the person's.
 */
final class RequestDesk
{
    /** Days after a request is resolved in which the person may reopen it; after that it is closed. */
    public const REOPEN_DAYS = 7;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly RequestCategories $categories,
        private readonly ServiceClock $clock,
    ) {}

    /** May work the requests of this queue: Manage HR for the HR queue, a system administrator for IT. */
    public function handlesQueue(User $user, string $queue): bool
    {
        return $queue === HrRequest::QUEUE_IT ? $user->role === Role::Administrator : $this->access->manages($user);
    }

    /**
     * @return list<string>
     */
    public function queuesOf(User $user): array
    {
        return array_values(array_filter(
            [HrRequest::QUEUE_HR, HrRequest::QUEUE_IT],
            fn (string $queue): bool => $this->handlesQueue($user, $queue),
        ));
    }

    /**
     * The person who raised it and the handlers of its queue; a confidential request never leaves HR, and a request
     * for HR reaches only the HR people who look after the person who raised it.
     */
    public function canSee(User $user, HrRequest $request): bool
    {
        if ($request->user_id === $user->id) {
            return true;
        }

        if ($request->confidential || $request->queue !== HrRequest::QUEUE_IT) {
            return $this->looksAfterRequester($user, $request);
        }

        return $this->handlesQueue($user, $request->queue);
    }

    /** Does HR for the person who raised the request; a request whose person is gone is the whole group's. */
    private function looksAfterRequester(User $user, HrRequest $request): bool
    {
        $requester = $request->user;

        return $requester === null ? $this->access->managesGroup($user) : $this->access->managesPerson($user, $requester);
    }

    /** A handler of the request's queue who did not raise it. */
    public function canHandle(User $user, HrRequest $request): bool
    {
        return $request->user_id !== $user->id && $this->canSee($user, $request);
    }

    /**
     * The people a request can be given to: the handlers of its queue, without the person who raised it. For the HR
     * queue that is the people who look after HR, and the administrators only when there is nobody else.
     *
     * @return Collection<int, User>
     */
    public function handlers(HrRequest $request): Collection
    {
        $others = fn (Collection $people): Collection => $people->reject(fn (User $user): bool => $user->id === $request->user_id)->values();

        if ($request->queue === HrRequest::QUEUE_IT && ! $request->confidential) {
            return $others(Departments::staff(User::query())->where('role', Role::Administrator->value)->orderBy('name')->get());
        }

        $requester = $request->user;
        $hr = $others($this->access->hrPeople(about: $requester));

        return $hr->isNotEmpty() ? $hr : $others($this->access->hrPeople(withAdministrators: true, about: $requester));
    }

    /**
     * @param  array{category: string, subject: string, details: string}  $input
     *
     * @throws LeaveDenied when the category is no longer on the list
     */
    public function raise(User $person, array $input): HrRequest
    {
        $category = $this->categories->find($input['category']);

        if ($category === null) {
            throw new LeaveDenied('Choose one of the listed categories.');
        }

        $now = CarbonImmutable::now();
        $request = HrRequest::create([
            'user_id' => $person->id,
            'category' => $category['key'],
            'category_label' => $category['label'],
            'queue' => $category['handler'],
            'confidential' => $category['confidential'],
            'subject' => trim($input['subject']),
            'details' => trim($input['details']),
            'status' => HrRequest::OPEN,
            'response_hours' => $category['response_hours'],
            'resolution_days' => $category['resolution_days'],
            'first_response_due_at' => $this->clock->responseDue($now, $category['response_hours']),
            'resolution_due_at' => $this->clock->resolutionDue($now, $category['resolution_days']),
        ]);
        $request->setRelation('user', $person);

        $this->audit->record('hr_request_raised', $person, 'hr_request', $request->id, null, $this->facts($request));

        foreach ($this->handlers($request) as $handler) {
            $handler->notify(new HrNotice(
                HrNotice::REQUEST_RAISED,
                $request->category_label.' request from '.$person->name,
                $this->about($request).' A first reply is due by '.ServiceClock::moment($request->first_response_due_at).'.',
                route('hr.requests.show', $request),
            ));
        }

        return $request;
    }

    /**
     * Adds a reply. A handler's first reply the person can read counts as the first response, takes an unassigned
     * request and starts work on it; the person's reply to a request that waits for them starts the clock again.
     *
     * @throws LeaveDenied
     */
    public function reply(HrRequest $request, User $actor, string $body, bool $internal = false, bool $tell = true): HrRequestReply
    {
        $handler = $this->canHandle($actor, $request);

        if (! $handler && $request->user_id !== $actor->id) {
            throw new LeaveDenied('Only the person who raised the request and the people handling it reply to it.');
        }

        if ($request->status === HrRequest::CLOSED) {
            throw new LeaveDenied('This request is closed. Raise a new one if you still need help.');
        }

        if (! $handler && ! $request->isActive()) {
            throw new LeaveDenied('This request is resolved. Reopen it to add to it.');
        }

        $internal = $internal && $handler;
        $reply = $request->replies()->create(['user_id' => $actor->id, 'body' => trim($body), 'internal' => $internal]);
        $this->audit->record('hr_request_replied', $actor, 'hr_request', $request->id, null, ['reply_id' => $reply->id, 'internal' => $internal]);

        if ($internal) {
            return $reply;
        }

        if ($handler) {
            $changes = ['first_responded_at' => $request->first_responded_at ?? now()];
            if ($request->assignee_id === null) {
                $changes['assignee_id'] = $actor->id;
            }
            $request->update($changes);
            if ($request->status === HrRequest::OPEN) {
                $this->move($request, HrRequest::IN_PROGRESS);
            }
            if ($tell) {
                $this->tellPerson($request, HrNotice::REQUEST_REPLY, $this->team($request).' replied to your request');
            }

            return $reply;
        }

        if ($request->status === HrRequest::WAITING) {
            $this->move($request, $request->assignee_id === null ? HrRequest::OPEN : HrRequest::IN_PROGRESS);
        }
        $this->tellHandlers($request, $actor, HrNotice::REQUEST_REPLY, $actor->name.' replied on '.lcfirst($request->reference()));

        return $reply;
    }

    /**
     * A handler moves the request on. Closed is final.
     *
     * @throws LeaveDenied
     */
    public function setStatus(HrRequest $request, User $actor, string $status): HrRequest
    {
        if (! $this->canHandle($actor, $request)) {
            throw new LeaveDenied($request->user_id === $actor->id
                ? 'Someone else handles a request you raised yourself.'
                : 'Only the people handling this request change its status.');
        }

        if (! isset(HrRequest::STATUSES[$status]) || $status === $request->status) {
            throw new LeaveDenied('Choose a different status.');
        }

        if ($request->status === HrRequest::CLOSED) {
            throw new LeaveDenied('This request is closed and cannot be changed.');
        }

        $before = $request->status;
        if ($status === HrRequest::RESOLVED || $status === HrRequest::CLOSED) {
            $request->first_responded_at ??= now();
        }
        $this->move($request, $status);
        $this->audit->record('hr_request_status_changed', $actor, 'hr_request', $request->id, ['status' => $before], ['status' => $status]);

        if ($status === HrRequest::RESOLVED) {
            $this->tellPerson($request, HrNotice::REQUEST_RESOLVED, 'Your request is resolved', $request->subject.'. If it is not sorted, reopen it within '.self::REOPEN_DAYS.' days.');
        } else {
            $this->tellPerson($request, HrNotice::REQUEST_REPLY, match ($status) {
                HrRequest::WAITING => 'Your request is waiting for you',
                HrRequest::CLOSED => 'Your request is closed',
                HrRequest::IN_PROGRESS => 'Your request is being worked on',
                default => 'Your request is open again',
            });
        }

        return $request;
    }

    /** The person may reopen until the end of the seventh day after the request was resolved. */
    public function canReopen(User $actor, HrRequest $request): bool
    {
        return $request->user_id === $actor->id
            && $request->status === HrRequest::RESOLVED
            && $request->resolved_at !== null
            && now()->lessThanOrEqualTo($request->resolved_at->addDays(self::REOPEN_DAYS));
    }

    /**
     * @throws LeaveDenied
     */
    public function reopen(HrRequest $request, User $actor): HrRequest
    {
        if ($request->user_id !== $actor->id) {
            throw new LeaveDenied('Only the person who raised the request reopens it.');
        }

        if (! $this->canReopen($actor, $request)) {
            throw new LeaveDenied($request->status === HrRequest::RESOLVED
                ? 'A request can be reopened for '.self::REOPEN_DAYS.' days after it is resolved. Raise a new one instead.'
                : 'Only a resolved request can be reopened.');
        }

        $this->move($request, $request->assignee_id === null ? HrRequest::OPEN : HrRequest::IN_PROGRESS);
        $this->audit->record('hr_request_reopened', $actor, 'hr_request', $request->id, ['status' => HrRequest::RESOLVED], ['status' => $request->status]);
        $this->tellHandlers($request, $actor, HrNotice::REQUEST_REPLY, $actor->name.' reopened '.lcfirst($request->reference()));

        return $request;
    }

    /**
     * A handler takes the request or gives it to another handler of the same queue; null leaves it unassigned.
     *
     * @throws LeaveDenied
     */
    public function assign(HrRequest $request, User $actor, ?User $assignee): HrRequest
    {
        if (! $this->canHandle($actor, $request)) {
            throw new LeaveDenied('Only the people handling this request assign it.');
        }

        if ($request->status === HrRequest::CLOSED) {
            throw new LeaveDenied('This request is closed and cannot be changed.');
        }

        if ($assignee !== null && (! $assignee->is_active || ! $this->canHandle($assignee, $request))) {
            throw new LeaveDenied($assignee->name.' does not handle these requests.');
        }

        $before = $request->assignee_id;
        $request->update(['assignee_id' => $assignee?->id]);
        $request->setRelation('assignee', $assignee);
        $this->audit->record('hr_request_assigned', $actor, 'hr_request', $request->id, ['assignee_id' => $before], ['assignee_id' => $assignee?->id]);

        if ($assignee !== null && $assignee->id !== $actor->id && $assignee->id !== $before) {
            $assignee->notify(new HrNotice(
                HrNotice::REQUEST_RAISED,
                $request->reference().' was given to you by '.$actor->name,
                $this->about($request),
                route('hr.requests.show', $request),
            ));
        }

        return $request;
    }

    /**
     * Tells the handlers of a queue, once per target, that a request has run past its first-reply or resolution
     * target. Safe to run as often as wanted.
     *
     * @return int how many notices of a missed target were raised
     */
    public function escalate(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $raised = 0;

        HrRequest::query()
            ->whereIn('status', HrRequest::ACTIVE)
            ->where(fn ($late) => $late
                ->where(fn ($response) => $response->whereNull('first_responded_at')->whereNull('response_escalated_at')->where('first_response_due_at', '<', $now))
                ->orWhere(fn ($resolution) => $resolution->whereNull('clock_stopped_at')->whereNull('resolution_escalated_at')->where('resolution_due_at', '<', $now)))
            ->with('user.employeeProfile')
            ->chunkById(200, function (Collection $requests) use ($now, &$raised): void {
                foreach ($requests as $request) {
                    $raised += $this->escalateOne($request, $now);
                }
            });

        return $raised;
    }

    /** The notices of a missed target for one request. @return int How many targets it missed. */
    private function escalateOne(HrRequest $request, CarbonImmutable $now): int
    {
        $raised = 0;

        $missed = [];
        if ($request->response_escalated_at === null && $this->clock->responseBreached($request, $now)) {
            $missed['response_escalated_at'] = 'No first reply yet on '.lcfirst($request->reference());
        }
        if ($request->resolution_escalated_at === null && $this->clock->resolutionBreached($request, $now)) {
            $missed['resolution_escalated_at'] = $request->reference().' is past its resolution target';
        }

        foreach ($missed as $column => $title) {
            $request->update([$column => $now]);
            $this->audit->record('hr_request_escalated', null, 'hr_request', $request->id, null, ['target' => $column === 'response_escalated_at' ? 'first_response' : 'resolution'], withoutClient: true);

            foreach ($this->handlers($request) as $handler) {
                $handler->notify(new HrNotice(
                    HrNotice::REQUEST_LATE,
                    $title,
                    $this->about($request).' Raised by '.($request->user?->name ?? 'someone who has left').' on '.ServiceClock::moment($request->created_at).'.',
                    route('hr.requests.show', $request),
                ));
            }
            $raised++;
        }

        return $raised;
    }

    /** Closes the requests resolved longer ago than the person had to reopen them. */
    public function closeSettled(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $settled = HrRequest::query()
            ->where('status', HrRequest::RESOLVED)
            ->where('resolved_at', '<', $now->subDays(self::REOPEN_DAYS))
            ->get();

        foreach ($settled as $request) {
            $request->update(['status' => HrRequest::CLOSED, 'closed_at' => $now]);
            $this->audit->record('hr_request_status_changed', null, 'hr_request', $request->id, ['status' => HrRequest::RESOLVED], ['status' => HrRequest::CLOSED], withoutClient: true);
        }

        return $settled->count();
    }

    /**
     * The handlers' queue: everything in the queues this person handles, except what they raised themselves.
     *
     * A page of fifty at a time; "late" is matched in the database: an open request past its first-reply or
     * resolution target, or a finished one resolved after its target.
     *
     * @param  array{status?: string|null, category?: string|null, assigned?: string|null, late?: bool}  $filters
     * @return LengthAwarePaginator<int, HrRequest>
     */
    public function queue(User $handler, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $status = (string) ($filters['status'] ?? '');
        $now = CarbonImmutable::now();

        return $this->handled($handler)
            ->when($status === '', fn ($query) => $query->whereIn('status', HrRequest::ACTIVE))
            ->when(isset(HrRequest::STATUSES[$status]), fn ($query) => $query->where('status', $status))
            ->when(! empty($filters['category']), fn ($query) => $query->where('category', $filters['category']))
            ->when(($filters['assigned'] ?? '') === 'mine', fn ($query) => $query->where('assignee_id', $handler->id))
            ->when(($filters['assigned'] ?? '') === 'unassigned', fn ($query) => $query->whereNull('assignee_id'))
            ->when(! empty($filters['late']), fn ($query) => $query->where(fn ($late) => $late
                ->where(fn ($open) => $open->whereIn('status', HrRequest::ACTIVE)->where(fn ($missed) => $missed
                    ->where(fn ($reply) => $reply->whereNull('first_responded_at')->whereNotNull('first_response_due_at')->where('first_response_due_at', '<', $now))
                    ->orWhere(fn ($resolve) => $resolve->whereNotNull('resolution_due_at')->whereRaw('resolution_due_at < coalesce(clock_stopped_at, ?)', [$now->format('Y-m-d H:i:s')]))))
                ->orWhere(fn ($finished) => $finished->whereNotIn('status', HrRequest::ACTIVE)->whereNotNull('resolution_due_at')
                    ->whereRaw('coalesce(clock_stopped_at, resolved_at, closed_at) > resolution_due_at'))))
            ->with('user:id,name', 'assignee:id,name')
            ->orderBy('resolution_due_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * This Dubai month in the queues the person handles.
     *
     * @return array{month: string, raised: int, resolved: int, on_time_share: int|null, median_response_hours: float|null}
     */
    public function monthSummary(User $handler, ?CarbonInterface $now = null): array
    {
        $local = CarbonImmutable::instance($now ?? now())->setTimezone(WorkingCalendar::TIMEZONE);
        [$from, $to] = [$local->startOfMonth()->utc(), $local->startOfMonth()->addMonth()->utc()];

        $raised = $this->handled($handler)->where('created_at', '>=', $from)->where('created_at', '<', $to)->get();
        $resolved = $this->handled($handler)->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to)
            ->whereIn('status', [HrRequest::RESOLVED, HrRequest::CLOSED])->get();

        $hours = $raised
            ->filter(fn (HrRequest $request): bool => $request->first_responded_at !== null)
            ->map(fn (HrRequest $request): float => $this->clock->minutesBetween($request->created_at, $request->first_responded_at) / 60)
            ->sort()->values();
        $middle = intdiv($hours->count(), 2);

        return [
            'month' => $local->format('F Y'),
            'raised' => $raised->count(),
            'resolved' => $resolved->count(),
            'on_time_share' => $resolved->isEmpty() ? null : (int) round(100 * $resolved->filter(fn (HrRequest $request): bool => $this->clock->resolvedOnTime($request))->count() / $resolved->count()),
            'median_response_hours' => match (true) {
                $hours->isEmpty() => null,
                $hours->count() % 2 === 1 => round($hours[$middle], 1),
                default => round(($hours[$middle - 1] + $hours[$middle]) / 2, 1),
            },
        ];
    }

    /**
     * The requests a handler works: IT's own when they are an IT handler, and the HR requests and confidential ones
     * of the people they look after for HR.
     *
     * @return Builder<HrRequest>
     */
    private function handled(User $handler): Builder
    {
        $handlesIt = $this->handlesQueue($handler, HrRequest::QUEUE_IT);
        $doesHr = $this->access->manages($handler);
        $people = $this->access->managed($handler);

        return HrRequest::query()
            ->where('user_id', '!=', $handler->id)
            ->where(fn ($visible) => $visible
                ->when($handlesIt, fn ($query) => $query->orWhere(fn ($it) => $it->where('queue', HrRequest::QUEUE_IT)->where('confidential', false)))
                ->when($doesHr, fn ($query) => $query->orWhere(fn ($hr) => $people->constrainByUser(
                    $hr->where(fn ($kind) => $kind->where('queue', '!=', HrRequest::QUEUE_IT)->orWhere('confidential', true)),
                    'user_id',
                )))
                ->when(! $handlesIt && ! $doesHr, fn ($query) => $query->whereRaw('1 = 0')));
    }

    /** Stops or restarts the resolution clock as the status asks, and stamps when the request was resolved or closed. */
    private function move(HrRequest $request, string $status): void
    {
        $now = CarbonImmutable::now();
        $request->status = $status;

        if (in_array($status, [HrRequest::OPEN, HrRequest::IN_PROGRESS], true)) {
            $request->resolution_due_at = $this->clock->resumedDue($request, $now);
            $request->clock_stopped_at = null;
            $request->resolved_at = null;
        } else {
            $request->clock_stopped_at ??= $now;
            $request->resolved_at = match ($status) {
                HrRequest::RESOLVED => $now,
                HrRequest::CLOSED => $request->resolved_at ?? $now,
                default => null,
            };
            $request->closed_at = $status === HrRequest::CLOSED ? $now : null;
        }

        $request->save();
    }

    private function tellPerson(HrRequest $request, string $kind, string $title, ?string $body = null): void
    {
        $request->user?->notify(new HrNotice($kind, $title, $body ?? $request->subject, route('hr.requests.show', $request)));
    }

    /** The person it is assigned to, or every handler of its queue while nobody has taken it. */
    private function tellHandlers(HrRequest $request, User $actor, string $kind, string $title): void
    {
        $assignee = $request->assignee;
        $people = $assignee !== null && $assignee->is_active && $this->canHandle($assignee, $request)
            ? collect([$assignee])
            : $this->handlers($request);

        foreach ($people->where('id', '!=', $actor->id) as $handler) {
            $handler->notify(new HrNotice($kind, $title, $this->about($request), route('hr.requests.show', $request)));
        }
    }

    /** What a notice to a handler says the request is about: never the subject of a confidential one. */
    private function about(HrRequest $request): string
    {
        return $request->confidential ? 'Confidential. Open it to read it.' : rtrim($request->subject, '.').'.';
    }

    private function team(HrRequest $request): string
    {
        return $request->queue === HrRequest::QUEUE_IT ? 'IT' : 'HR';
    }

    /** @return array<string, mixed> */
    private function facts(HrRequest $request): array
    {
        return [
            'user_id' => $request->user_id,
            'category' => $request->category,
            'queue' => $request->queue,
            'confidential' => $request->confidential,
        ];
    }
}
