@php
    use App\Hr\Helpdesk\RequestDesk;
    use App\Hr\Helpdesk\ServiceClock;
    use App\Models\HrRequest;

    $team = $hrRequest->queue === HrRequest::QUEUE_IT ? 'IT' : 'HR';
    $mayReply = $handler ? $hrRequest->status !== HrRequest::CLOSED : $hrRequest->isActive();
@endphp
<x-layouts.app :title="$hrRequest->reference()">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.requests.index') }}{{ $handler ? '#queue' : '#mine' }}">Back to HR requests</a></p>
    <h1>{{ $hrRequest->subject }}</h1>
    <p class="muted">
        {{ $hrRequest->reference() }} · {{ $hrRequest->category_label }} · raised by {{ $hrRequest->user?->name ?? 'someone who has left' }} on {{ ServiceClock::moment($hrRequest->created_at) }}
        @if ($hrRequest->confidential) · <span class="pill pill-gray">Confidential: only {{ $handler ? 'the person' : 'you' }} and HR see this</span>@endif
    </p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card">
        <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
            <span class="pill {{ $hrRequest->statusPill() }}">{{ ! $handler && $hrRequest->status === HrRequest::WAITING ? 'Waiting for you' : $hrRequest->statusLabel() }}</span>
            <span class="pill {{ $standing['pill'] }}">{{ $standing['label'] }}</span>
            <span class="meta">{{ $hrRequest->assignee ? 'With '.$hrRequest->assignee->name : 'With '.$team.', not yet taken by one person' }}</span>
        </div>
        <p class="meta" style="margin-top:8px">
            First reply: {{ $hrRequest->first_responded_at ? 'given '.ServiceClock::moment($hrRequest->first_responded_at) : 'due '.ServiceClock::moment($hrRequest->first_response_due_at) }}
            (target {{ $hrRequest->response_hours }} working {{ $hrRequest->response_hours === 1 ? 'hour' : 'hours' }}).
            Resolution:
            @if ($hrRequest->resolved_at)
                {{ $hrRequest->status === HrRequest::CLOSED ? 'closed' : 'resolved' }} {{ ServiceClock::moment($hrRequest->resolved_at) }}
            @elseif ($hrRequest->clock_stopped_at)
                the clock is stopped while the request waits for {{ $handler ? 'the person' : 'you' }}
            @else
                due {{ ServiceClock::moment($hrRequest->resolution_due_at) }}
            @endif
            (target {{ $hrRequest->resolution_days }} working {{ $hrRequest->resolution_days === 1 ? 'day' : 'days' }}).
        </p>

        @if ($handler && $hrRequest->status !== HrRequest::CLOSED)
            <div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-end;margin-top:8px">
                @if ($hrRequest->assignee_id !== auth()->id())
                    <form method="POST" action="{{ route('hr.requests.assign', $hrRequest) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="assignee" value="{{ auth()->id() }}">
                        <button type="submit" class="primary">Take this request</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('hr.requests.assign', $hrRequest) }}" class="row" style="gap:6px;align-items:flex-end">
                    @csrf @method('PUT')
                    <div class="field">
                        <label for="assignee">Assigned to</label>
                        <select id="assignee" name="assignee">
                            <option value="">Nobody yet</option>
                            @foreach ($handlers as $person)
                                <option value="{{ $person->id }}" @selected($hrRequest->assignee_id === $person->id)>{{ $person->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit">Assign</button>
                </form>
                <form method="POST" action="{{ route('hr.requests.status', $hrRequest) }}" class="row" style="gap:6px;align-items:flex-end">
                    @csrf @method('PUT')
                    <div class="field">
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            @foreach (HrRequest::STATUSES as $value => $label)
                                <option value="{{ $value }}" @selected($hrRequest->status === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit">Change status</button>
                </form>
            </div>
        @endif

        @if ($canReopen)
            <form method="POST" action="{{ route('hr.requests.reopen', $hrRequest) }}" style="margin-top:8px" data-confirm="Reopen this request?">
                @csrf
                <button type="submit">Not sorted yet: reopen</button>
                <span class="meta">You can reopen it until {{ ServiceClock::moment($hrRequest->resolved_at->addDays(RequestDesk::REOPEN_DAYS)) }}.</span>
            </form>
        @endif
    </div>

    <div class="card" id="thread">
        <h2>Conversation</h2>
        <div style="border-left:3px solid #d0d7de;padding-left:10px;margin-bottom:12px">
            <p class="meta">{{ $hrRequest->user?->name ?? 'Someone who has left' }} · {{ ServiceClock::moment($hrRequest->created_at) }}</p>
            <p style="white-space:pre-wrap">{{ $hrRequest->details }}</p>
        </div>
        @foreach ($replies as $reply)
            <div style="border-left:3px solid {{ $reply->internal ? '#d4a72c' : '#d0d7de' }};padding-left:10px;margin-bottom:12px">
                <p class="meta">
                    {{ $reply->author?->name ?? 'Someone who has left' }} · {{ ServiceClock::moment($reply->created_at) }}
                    @if ($reply->internal) <span class="pill pill-amber">Internal note: {{ $hrRequest->user?->name ?? 'the person' }} does not see this</span>@endif
                </p>
                <p style="white-space:pre-wrap">{{ $reply->body }}</p>
            </div>
        @endforeach

        @if ($mayReply)
            <form method="POST" action="{{ route('hr.requests.reply', $hrRequest) }}">
                @csrf
                <div class="field">
                    <label for="reply-body">{{ $handler ? 'Reply or note' : 'Your reply' }}</label>
                    <textarea id="reply-body" name="body" rows="4" maxlength="5000" required class="hrc-input" style="width:100%">{{ old('body') }}</textarea>
                </div>
                @if ($handler)
                    <div class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-end">
                        <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="internal" value="1" @checked(old('internal'))> Internal note, hidden from {{ $hrRequest->user?->name ?? 'the person' }}</label>
                        <div class="field">
                            <label for="reply-status">After replying</label>
                            <select id="reply-status" name="status">
                                <option value="">Keep working on it</option>
                                <option value="{{ HrRequest::WAITING }}" @selected(old('status') === HrRequest::WAITING)>Wait for the person (stops the clock)</option>
                                <option value="{{ HrRequest::RESOLVED }}" @selected(old('status') === HrRequest::RESOLVED)>Mark as resolved</option>
                            </select>
                        </div>
                    </div>
                @endif
                <button type="submit" class="primary">{{ $handler ? 'Send' : 'Send reply' }}</button>
            </form>
        @elseif ($hrRequest->status === HrRequest::CLOSED)
            <p class="muted">This request is closed. Raise a new one if you still need help.</p>
        @elseif (! $handler)
            <p class="muted">This request is resolved.{{ $canReopen ? ' Reopen it above if it is not sorted.' : '' }}</p>
        @endif
    </div>
</x-layouts.app>
