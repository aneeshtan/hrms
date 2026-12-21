@php
    use App\Hr\Engage\Surveys;
    use App\Http\Controllers\Hr\SurveyController;
    use App\Models\HrSuggestion;
    use App\Models\HrSurvey;
    use App\Models\HrSurveyQuestion;

    $suggestionPill = ['new' => 'amber', 'noted' => 'gray', 'in_progress' => 'blue', 'done' => 'green'];
@endphp
<x-layouts.app title="Surveys">
    @include('hr.partials.nav')
    <h1>Surveys</h1>
    <p class="muted">Surveys HR has sent you are listed here. You answer each one once. The suggestion box is always open, and never records who wrote a suggestion.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
    @endif

    <div class="card" id="waiting">
        <h2>Waiting for you ({{ $waiting->count() }})</h2>
        @if ($waiting->isEmpty())
            <p class="muted">No survey is waiting for you.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Survey</th><th>About</th><th>Answers</th><th>Closes</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($waiting as $invitation)
                            <tr>
                                <td>{{ $invitation->survey->title }}</td>
                                <td>{{ $invitation->about?->name ?? '—' }}</td>
                                <td><span class="pill {{ $invitation->survey->is_anonymous ? 'pill-green' : 'pill-gray' }}">{{ $invitation->survey->is_anonymous ? 'Anonymous' : 'HR sees your name' }}</span></td>
                                <td>{{ $invitation->closes_on?->format('j M Y') ?? 'No closing date' }}</td>
                                <td><a href="{{ route('hr.surveys.answer', $invitation) }}">Answer now</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="suggest">
        <h2>Suggestion box</h2>
        <p class="muted">Tell HR what would make this a better place to work. Your name is not saved with it, and only the date is kept.</p>
        <form method="POST" action="{{ route('hr.suggestions.store') }}">
            @csrf
            <div class="field">
                <label for="suggestion-body">Your suggestion</label>
                <textarea id="suggestion-body" name="body" rows="3" maxlength="2000" class="hrc-input" style="width:100%" required>{{ old('body') }}</textarea>
            </div>
            <button type="submit" class="primary">Post without my name</button>
        </form>
    </div>

    <div class="card" id="you-said">
        <h2>You said, we did</h2>
        @if ($answered->isEmpty())
            <p class="muted">HR's replies to suggestions will be listed here.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>You said</th><th>We did</th><th>Status</th><th>Replied</th></tr></thead>
                    <tbody>
                        @foreach ($answered as $suggestion)
                            <tr>
                                <td>{{ $suggestion->body }}</td>
                                <td>{{ $suggestion->reply }}</td>
                                <td><span class="pill pill-{{ $suggestionPill[$suggestion->status] ?? 'gray' }}">{{ $suggestion->statusLabel() }}</span></td>
                                <td>{{ $suggestion->replied_on?->format('j M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($manages)
        <div class="card" id="surveys">
            <h2>All surveys ({{ $surveys->count() }})</h2>
            @if ($surveys->isEmpty())
                <p class="muted">There are no surveys yet. Add the built-in set: a new-joiner survey at day 30 and day 90, a buddy survey at day 30, a manager survey at day 90 and an exit survey. They are sent by themselves each morning.</p>
                @if ($managesGroup)
                    <form method="POST" action="{{ route('hr.surveys.defaults') }}">
                        @csrf
                        <button type="submit" class="primary">Add the built-in surveys</button>
                    </form>
                @else
                    <p class="muted">The built-in surveys are added by HR for the whole group.</p>
                @endif
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Survey</th><th>Kind</th><th>Answers</th><th>Questions</th><th>Sent to</th><th>Answered</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($surveys as $survey)
                                <tr>
                                    <td>{{ $survey->title }}</td>
                                    <td>{{ $survey->kindLabel() }}</td>
                                    <td>{{ $survey->is_anonymous ? 'Anonymous' : 'Named' }}</td>
                                    <td>{{ $survey->questions_count }}</td>
                                    <td>{{ $survey->invitations_count }}</td>
                                    <td>{{ $survey->answered_count }}</td>
                                    <td>
                                        <a href="{{ route('hr.surveys.results', $survey) }}">Results</a>
                                        @if ($survey->invitations_count === 0)
                                            <form method="POST" action="{{ route('hr.surveys.destroy', $survey) }}" data-confirm="Remove this survey?" style="display:inline">
                                                @csrf @method('DELETE')
                                                <button type="submit">Remove</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <details class="hr-action" id="send">
                    <summary>Send a survey</summary>
                    @foreach ($surveys as $survey)
                        <form method="POST" action="{{ route('hr.surveys.send', $survey) }}" data-confirm="Send this survey now?" style="margin-top:12px">
                            @csrf
                            <h3>{{ $survey->title }}</h3>
                            <div class="fields">
                                <div class="field">
                                    <label for="audience-{{ $survey->id }}">Send to</label>
                                    <select id="audience-{{ $survey->id }}" name="audience" required>
                                        <option value="all">Everyone</option>
                                        <option value="department">One department</option>
                                        <option value="people">Chosen people</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="department-{{ $survey->id }}">Department (if one department)</label>
                                    <select id="department-{{ $survey->id }}" name="department_id">
                                        <option value="">—</option>
                                        @foreach ($departments as $department)
                                            <option value="{{ $department->id }}">{{ $department->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="people-{{ $survey->id }}">People (if chosen people)</label>
                                    <select id="people-{{ $survey->id }}" name="people[]" multiple size="5">
                                        @foreach ($staff as $member)
                                            <option value="{{ $member->id }}">{{ $member->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="closes-{{ $survey->id }}">Closing date</label>
                                    <input id="closes-{{ $survey->id }}" name="closes_on" type="date" min="{{ $today->toDateString() }}" value="{{ $today->addDays(14)->toDateString() }}" required>
                                </div>
                            </div>
                            <button type="submit">Send "{{ $survey->title }}"</button>
                        </form>
                    @endforeach
                </details>
            @endif
        </div>

        <div class="card" id="new-survey">
            <details class="hr-action" @if ($errors->any() || old('title')) open @endif>
                <summary>New survey</summary>
                <form method="POST" action="{{ route('hr.surveys.store') }}">
                    @csrf
                    <div class="fields">
                        <div class="field"><label for="survey-title">Title</label><input id="survey-title" name="title" maxlength="160" value="{{ old('title') }}" required></div>
                        <div class="field">
                            <label for="survey-kind">Kind</label>
                            <select id="survey-kind" name="kind" required>
                                @foreach (HrSurvey::KINDS as $kind => $label)
                                    <option value="{{ $kind }}" @selected(old('kind', 'pulse') === $kind)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="survey-day">Sent by itself (new joiner kinds only)</label>
                            <select id="survey-day" name="send_day">
                                <option value="30" @selected((string) old('send_day') === '30')>30 days after joining</option>
                                <option value="90" @selected((string) old('send_day') === '90')>90 days after joining</option>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label for="survey-intro">Introduction shown above the questions</label>
                        <textarea id="survey-intro" name="intro" rows="2" maxlength="1000" class="hrc-input" style="width:100%">{{ old('intro') }}</textarea>
                    </div>
                    <div class="row" style="gap:12px;flex-wrap:wrap">
                        <div class="field">
                            <label for="survey-country">Country</label>
                            <select id="survey-country" name="country_code">
                                @if ($managesGroup)<option value="">Every country</option>@endif
                                @unless ($managesGroup)<option value="">Choose a company instead</option>@endunless
                                @foreach ($choices['countries'] as $country)
                                    <option value="{{ $country }}" @selected(old('country_code') === $country)>{{ $country }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="survey-company">Company</label>
                            <select id="survey-company" name="company_id">
                                <option value="">Every company</option>
                                @foreach ($choices['companies'] as $id => $name)
                                    <option value="{{ $id }}" @selected((int) old('company_id') === $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="survey-department">Department</label>
                            <select id="survey-department" name="department_id">
                                <option value="">Every department</option>
                                @foreach ($departments as $department)
                                    <option value="{{ $department->id }}" @selected((int) old('department_id') === $department->id)>{{ $department->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    @unless ($managesGroup)<p class="meta">A survey you make is sent only to people in the company or country you choose.</p>@endunless
                    <p><label><input type="checkbox" name="is_anonymous" value="1" @checked(old('is_anonymous'))> Anonymous: answers are stored without the person, and results show only from {{ Surveys::MIN_ANONYMOUS }} answers</label></p>

                    <h3>Questions</h3>
                    <p class="muted">Fill in as many rows as you need, in the order they should be asked. For "one choice from a list", give the choices separated by commas.</p>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>#</th><th>Question</th><th>Answer type</th><th>Choices</th><th>Must answer</th></tr></thead>
                            <tbody>
                                @for ($row = 0; $row < SurveyController::QUESTION_ROWS; $row++)
                                    <tr>
                                        <td>{{ $row + 1 }}</td>
                                        <td><label class="hrc-sr-only" for="q-label-{{ $row }}">Question {{ $row + 1 }}</label><input id="q-label-{{ $row }}" name="questions[{{ $row }}][label]" maxlength="300" value="{{ old("questions.$row.label") }}"></td>
                                        <td>
                                            <label class="hrc-sr-only" for="q-type-{{ $row }}">Answer type of question {{ $row + 1 }}</label>
                                            <select id="q-type-{{ $row }}" name="questions[{{ $row }}][type]">
                                                @foreach (HrSurveyQuestion::TYPES as $type => $label)
                                                    <option value="{{ $type }}" @selected(old("questions.$row.type") === $type)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td><label class="hrc-sr-only" for="q-options-{{ $row }}">Choices of question {{ $row + 1 }}</label><input id="q-options-{{ $row }}" name="questions[{{ $row }}][options]" maxlength="600" placeholder="e.g. Office, Home, Both" value="{{ old("questions.$row.options") }}"></td>
                                        <td><label><input type="checkbox" name="questions[{{ $row }}][is_required]" value="1" @checked(old("questions.$row.is_required", old('title') === null))> <span class="hrc-sr-only">Question {{ $row + 1 }} must be answered</span></label></td>
                                    </tr>
                                @endfor
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="primary">Save survey</button>
                </form>
            </details>
        </div>

        @if ($managesGroup)
        <div class="card" id="exit-themes">
            <h2>Exit themes, last 12 months</h2>
            @if ($exitThemes === [])
                <p class="muted">No exit survey has been answered in the last 12 months.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Main reason for leaving</th><th>People</th></tr></thead>
                        <tbody>
                            @foreach ($exitThemes as $reason => $total)
                                <tr><td>{{ $reason }}</td><td>{{ $total }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="card" id="suggestions">
            <h2>Suggestions received ({{ $suggestions->count() }})</h2>
            @if ($suggestions->isEmpty())
                <p class="muted">Nothing has been posted to the suggestion box yet.</p>
            @else
                <p class="muted">A suggestion you reply to is shown to everyone under "You said, we did", together with your reply.</p>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Posted</th><th>Suggestion</th><th>Status</th><th>Reply for everyone</th></tr></thead>
                        <tbody>
                            @foreach ($suggestions as $suggestion)
                                <tr>
                                    <td>{{ $suggestion->posted_on->format('j M Y') }}</td>
                                    <td>{{ $suggestion->body }}</td>
                                    <td><span class="pill pill-{{ $suggestionPill[$suggestion->status] ?? 'gray' }}">{{ $suggestion->statusLabel() }}</span></td>
                                    <td>
                                        <form method="POST" action="{{ route('hr.suggestions.update', $suggestion) }}" class="row">
                                            @csrf @method('PUT')
                                            <label class="hrc-sr-only" for="s-status-{{ $suggestion->id }}">Status</label>
                                            <select id="s-status-{{ $suggestion->id }}" name="status" required>
                                                @foreach (HrSuggestion::STATUSES as $status => $label)
                                                    @if ($status !== 'new')
                                                        <option value="{{ $status }}" @selected($suggestion->status === $status)>{{ $label }}</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                            <label class="hrc-sr-only" for="s-reply-{{ $suggestion->id }}">Reply</label>
                                            <input id="s-reply-{{ $suggestion->id }}" name="reply" maxlength="1000" value="{{ $suggestion->reply }}" placeholder="What we did about it">
                                            <button type="submit">Save</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
        @endif
    @endif
</x-layouts.app>
