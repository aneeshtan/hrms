@php
    use App\Models\HrAwardNomination;

    $nominationPill = [HrAwardNomination::PENDING => 'amber', HrAwardNomination::VALIDATED => 'green', HrAwardNomination::REJECTED => 'red'];
    $nominationLabel = [HrAwardNomination::PENDING => 'With HR', HrAwardNomination::VALIDATED => 'Validated', HrAwardNomination::REJECTED => 'Not taken forward'];
@endphp
<x-layouts.app title="Recognition">
    @include('hr.partials.nav')
    <h1>Recognition</h1>
    <p class="muted">Thank a colleague, read company announcements and nominate someone for a peer award.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="announcements">
        <h2>Announcements</h2>
        @forelse ($announcements as $announcement)
            <div style="margin-bottom:14px">
                <h3>
                    {{ $announcement->title }}
                    @if ($announcement->is_pinned)<span class="pill pill-blue">Pinned</span>@endif
                </h3>
                <p>{!! nl2br(e($announcement->body)) !!}</p>
                <p class="muted">
                    {{ $announcement->author?->name ?? 'HR' }} · {{ $announcement->created_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y') }}
                    @if ($announcement->expires_on) · shown until {{ $announcement->expires_on->format('j M Y') }}@endif
                </p>
                @if ($managesGroup)
                    <form method="POST" action="{{ route('hr.recognition.announcements.destroy', $announcement) }}" data-confirm="Remove this announcement for everyone?">
                        @csrf @method('DELETE')
                        <button type="submit">Remove</button>
                    </form>
                @endif
            </div>
        @empty
            <p class="muted">There are no announcements at the moment.</p>
        @endforelse

        @if ($managesGroup)
            <details class="hr-action">
                <summary>Post an announcement</summary>
                <form method="POST" action="{{ route('hr.recognition.announcements.store') }}" data-confirm="Post this to everyone on staff?">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="announce-title">Title</label><input id="announce-title" name="title" maxlength="160" value="{{ old('title') }}" required></div>
                        <div class="field"><label for="announce-expires">Show until (optional)</label><input id="announce-expires" name="expires_on" type="date" min="{{ $today->toDateString() }}" value="{{ old('expires_on') }}"></div>
                    </div>
                    <div class="field">
                        <label for="announce-body">Text</label>
                        <textarea id="announce-body" name="body" rows="4" maxlength="5000" class="hrc-input" style="width:100%" required>{{ old('body') }}</textarea>
                    </div>
                    <p><label><input type="checkbox" name="is_pinned" value="1" @checked(old('is_pinned'))> Pin above the other announcements</label></p>
                    <button type="submit" class="primary">Post announcement</button>
                </form>
            </details>
        @endif
    </div>

    <div class="card" id="thanks">
        <h2>Say thank you</h2>
        <form method="POST" action="{{ route('hr.recognition.thanks.store') }}">
            @csrf
            <div class="fields">
                <div class="field">
                    @include('hr.partials.person-picker', ['name' => 'to', 'id' => 'thanks-to', 'label' => 'Colleague', 'value' => old('to'), 'valueName' => $thankedName, 'scope' => 'all', 'required' => true, 'exclude' => auth()->id(), 'placeholder' => 'Type a name'])
                </div>
                <div class="field">
                    <label for="thanks-value">Company value they showed</label>
                    <select id="thanks-value" name="value" required>
                        @foreach ($values as $value)
                            <option value="{{ $value }}" @selected(old('value') === $value)>{{ $value }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="field">
                <label for="thanks-message">What you are thanking them for (up to 300 characters)</label>
                <textarea id="thanks-message" name="message" rows="2" maxlength="300" class="hrc-input" style="width:100%" required>{{ old('message') }}</textarea>
            </div>
            <button type="submit" class="primary">Post thank-you</button>
            <span class="meta">Everyone on staff can read it.</span>
        </form>

        <h3>This week ({{ $thanks->count() }})</h3>
        @if ($thanks->isEmpty())
            <p class="muted">Nobody has been thanked yet this week. Be the first.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>To</th><th>From</th><th>Value</th><th>Message</th><th>Day</th>@if ($manages)<th></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($thanks as $message)
                            <tr>
                                <td>{{ $message->to?->name ?? 'Former colleague' }}</td>
                                <td>{{ $message->from?->name ?? 'Former colleague' }}</td>
                                <td><span class="pill pill-blue">{{ $message->value }}</span></td>
                                <td>{{ $message->message }}</td>
                                <td>{{ $message->created_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('D j M') }}</td>
                                @if ($manages)
                                    <td>
                                        <form method="POST" action="{{ route('hr.recognition.thanks.hide', $message) }}" data-confirm="Hide this message from everyone?">
                                            @csrf @method('PUT')
                                            <button type="submit">Hide</button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h3>Thanked this month</h3>
        @if ($monthCounts->isEmpty())
            <p class="muted">No thank-yous yet this month.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Thank-yous in {{ $today->format('F') }}</th></tr></thead>
                    <tbody>
                        @foreach ($monthCounts as $line)
                            <tr><td>{{ $line['name'] }}</td><td>{{ $line['total'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="awards">
        <h2>Peer awards</h2>
        @if ($openWindows->isEmpty())
            <p class="muted">Nominations are closed at the moment. HR announces when the next round opens.</p>
        @else
            <form method="POST" action="{{ route('hr.recognition.nominations.store') }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="nominate-window">Award</label>
                        <select id="nominate-window" name="window" required>
                            @foreach ($openWindows as $window)
                                <option value="{{ $window->id }}">{{ $window->name }} (open until {{ $window->closes_on->format('j M Y') }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        @include('hr.partials.person-picker', ['name' => 'nominee', 'id' => 'nominate-who', 'label' => 'Colleague', 'value' => old('nominee'), 'valueName' => $nomineeName, 'scope' => 'all', 'required' => true, 'exclude' => auth()->id(), 'placeholder' => 'Type a name'])
                    </div>
                </div>
                <div class="field">
                    <label for="nominate-reason">Why they deserve it</label>
                    <textarea id="nominate-reason" name="reason" rows="3" maxlength="1000" class="hrc-input" style="width:100%" required>{{ old('reason') }}</textarea>
                </div>
                <button type="submit" class="primary">Nominate</button>
                <span class="meta">Only HR reads your reason. You can nominate each colleague once per award.</span>
            </form>
        @endif

        @if ($myNominations->isNotEmpty())
            <h3>My nominations</h3>
            <div class="scroll">
                <table>
                    <thead><tr><th>Award</th><th>Colleague</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($myNominations as $nomination)
                            <tr>
                                <td>{{ $nomination->window?->name }}</td>
                                <td>{{ $nomination->nominee?->name ?? 'Former colleague' }}</td>
                                <td><span class="pill pill-{{ $nominationPill[$nomination->status] ?? 'gray' }}">{{ $nominationLabel[$nomination->status] ?? $nomination->status }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h3>Winners</h3>
        @if ($winners->isEmpty())
            <p class="muted">Winners are listed here once HR names them.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Award</th><th>Winner</th><th>Certificate</th></tr></thead>
                    <tbody>
                        @foreach ($winners as $nomination)
                            <tr>
                                <td>{{ $nomination->window?->name }}</td>
                                <td>{{ $nomination->nominee?->name ?? 'Former colleague' }}</td>
                                <td>
                                    @if ($manages || $nomination->nominee_id === auth()->id())
                                        <a href="{{ route('hr.recognition.nominations.certificate', $nomination) }}">Download PDF</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($manages)
        <div class="card" id="nominations">
            <h2>Nominations to decide ({{ $nominations->where('status', HrAwardNomination::PENDING)->count() }})</h2>
            @if ($nominations->isEmpty())
                <p class="muted">No nominations yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Award</th><th>Nominee</th><th>Nominated by</th><th>Reason</th><th>Status</th><th>Decision</th></tr></thead>
                        <tbody>
                            @foreach ($nominations as $nomination)
                                <tr>
                                    <td>{{ $nomination->window?->name }}</td>
                                    <td>{{ $nomination->nominee?->name ?? 'Former colleague' }}</td>
                                    <td>{{ $nomination->nominator?->name ?? 'Former colleague' }}</td>
                                    <td>{{ $nomination->reason }}</td>
                                    <td>
                                        <span class="pill pill-{{ $nominationPill[$nomination->status] ?? 'gray' }}">{{ ucfirst($nomination->status) }}</span>
                                        @if ($nomination->hasCertificate())<span class="pill pill-blue">Winner</span>@endif
                                    </td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.recognition.nominations.update', $nomination) }}" class="row">
                                            @csrf @method('PUT')
                                            @if ($nomination->status !== HrAwardNomination::VALIDATED)
                                                <button type="submit" name="action" value="validate" class="primary">Validate</button>
                                            @endif
                                            @if ($nomination->status !== HrAwardNomination::REJECTED)
                                                <button type="submit" name="action" value="reject">Reject</button>
                                            @endif
                                            @if ($nomination->status === HrAwardNomination::VALIDATED)
                                                <button type="submit" name="action" value="{{ $nomination->is_winner ? 'not_winner' : 'winner' }}">{{ $nomination->is_winner ? 'Not a winner' : 'Mark as winner' }}</button>
                                            @endif
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if ($managesGroup)
        <div class="card" id="windows">
            <h2>Nomination windows</h2>
            <form method="POST" action="{{ route('hr.recognition.windows.store') }}">
                @csrf
                <div class="fields">
                    <div class="field"><label for="window-name">Award name</label><input id="window-name" name="name" maxlength="120" value="{{ old('name', 'Spark awards '.substr($suggestedWindow['opens_on'], 0, 4)) }}" required></div>
                    <div class="field"><label for="window-opens">Opens on</label><input id="window-opens" name="opens_on" type="date" value="{{ old('opens_on', $suggestedWindow['opens_on']) }}" required></div>
                    <div class="field"><label for="window-closes">Closes on</label><input id="window-closes" name="closes_on" type="date" value="{{ old('closes_on', $suggestedWindow['closes_on']) }}" required></div>
                </div>
                <button type="submit">Open nomination window</button>
            </form>
            @if ($windows->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Award</th><th>Dates</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($windows as $window)
                                <tr>
                                    <td>{{ $window->name }}</td>
                                    <td>{{ $window->period() }}</td>
                                    <td>
                                        @if ($window->isOpen($today))<span class="pill pill-green">Open</span>
                                        @elseif ($window->opens_on->gt($today))<span class="pill pill-gray">Not open yet</span>
                                        @else<span class="pill pill-gray">Closed</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="card" id="values">
            <h2>Company values</h2>
            <p class="muted">A thank-you is given under one of these. One value per line.</p>
            <form method="POST" action="{{ route('hr.recognition.values') }}">
                @csrf @method('PUT')
                <div class="field">
                    <label for="values-list">Values</label>
                    <textarea id="values-list" name="values" rows="5" maxlength="1000" class="hrc-input" style="width:100%" required>{{ implode("\n", $values) }}</textarea>
                </div>
                <button type="submit">Save values</button>
            </form>
        </div>
        @endif
    @endif
</x-layouts.app>
