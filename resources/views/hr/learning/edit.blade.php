<x-layouts.app title="Course: {{ $course->title }}">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.learning.index') }}#builder">Back to Learning</a></p>
    <h1 id="top">{{ $course->title }}</h1>
    <p>
        <span class="pill {{ $course->isPublished() ? 'pill-green' : 'pill-gray' }}">{{ $course->isPublished() ? 'Published' : 'Draft' }}</span>
        @if ($course->mandatory)<span class="pill pill-red">Mandatory</span>@endif
        @if ($course->day_one)<span class="pill pill-blue">First week</span>@endif
        <span class="meta">For {{ $audienceText }} ({{ $audienceCount }} {{ $audienceCount === 1 ? 'person' : 'people' }} on staff) · Pass mark {{ $course->pass_mark }}% · {{ $course->max_attempts ? $course->max_attempts.' attempts' : 'No limit on attempts' }}</span>
    </p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
        </ul>
    @endif

    <div class="card">
        @if ($course->isPublished())
            <form method="POST" action="{{ route('hr.learning.courses.status', $course) }}" class="row" data-confirm="Take {{ $course->title }} back to draft? Staff will no longer see it.">
                @csrf @method('PUT')
                <input type="hidden" name="status" value="draft">
                <button type="submit">Back to draft</button>
                <a href="{{ route('hr.learning.courses.show', $course) }}">See it as staff do</a>
            </form>
        @else
            <form method="POST" action="{{ route('hr.learning.courses.status', $course) }}" class="row" data-confirm="Publish {{ $course->title }}?{{ $course->isAssigned() ? ' It is given at once to everyone it is for.' : '' }}">
                @csrf @method('PUT')
                <input type="hidden" name="status" value="published">
                <button type="submit" class="primary">Publish</button>
                <span class="meta">{{ $course->mandatory ? 'Publishing gives the course to everyone it is for and tells them in the bell.' : ($course->day_one ? 'Publishing gives the course to people who joined in the last 7 days.' : 'Publishing puts the course in the catalogue of everyone it is for.') }}</span>
            </form>
        @endif
    </div>

    <div class="card" id="steps">
        <h2>Steps ({{ $course->steps->count() }})</h2>
        @if ($course->steps->isEmpty())
            <p class="muted">No step yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>#</th><th>Step</th><th>Kind</th><th>Content</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($course->steps as $step)
                            <tr>
                                <td>{{ $loop->iteration }}</td>
                                <td>{{ $step->title }}</td>
                                <td>{{ $step->kindLabel() }}</td>
                                <td>
                                    @if ($step->kind === 'slides' && $step->document)
                                        <a href="{{ route('hr.learning.steps.open', $step) }}" target="_blank" rel="noopener">{{ $step->document->original_name }}</a>
                                    @elseif ($step->kind === 'video')
                                        <a href="{{ $step->video_url }}" target="_blank" rel="noopener noreferrer">{{ \Illuminate\Support\Str::limit($step->video_url, 60) }}</a>
                                    @else
                                        {{ \Illuminate\Support\Str::limit((string) $step->body, 80) }}
                                    @endif
                                </td>
                                <td class="row" style="gap:4px">
                                    @foreach (['up' => 'Up', 'down' => 'Down'] as $direction => $label)
                                        <form method="POST" action="{{ route('hr.learning.steps.move', $step) }}">
                                            @csrf @method('PUT')
                                            <input type="hidden" name="direction" value="{{ $direction }}">
                                            <button type="submit" @disabled(($direction === 'up' && $loop->parent->first) || ($direction === 'down' && $loop->parent->last))>{{ $label }}</button>
                                        </form>
                                    @endforeach
                                    <form method="POST" action="{{ route('hr.learning.steps.destroy', $step) }}" data-confirm="Remove the step {{ $step->title }}? Progress people made on it is removed too.">
                                        @csrf @method('DELETE')
                                        <button type="submit">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action" @if ($course->steps->isEmpty()) open @endif>
            <summary>Add a step</summary>
            <form method="POST" action="{{ route('hr.learning.steps.store', $course) }}" enctype="multipart/form-data">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="step-kind">Kind</label>
                        <select id="step-kind" name="kind" required>
                            @foreach (\App\Models\HrCourseStep::KINDS as $kind => $label)
                                <option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field" style="flex:2"><label for="step-title">Title</label><input id="step-title" name="title" maxlength="160" required value="{{ old('title') }}"></div>
                </div>
                <div class="fields">
                    <div class="field"><label for="step-pdf">Slides: the deck as a PDF (up to 20 MB)</label><input id="step-pdf" name="pdf" type="file" accept=".pdf,application/pdf"></div>
                    <div class="field" style="flex:2"><label for="step-video">Video: link to the video (https://)</label><input id="step-video" name="video_url" type="url" maxlength="500" placeholder="https://" value="{{ old('video_url') }}"></div>
                </div>
                <div class="field"><label for="step-body">Text page: the text</label><textarea id="step-body" name="body" rows="6" maxlength="20000">{{ old('body') }}</textarea></div>
                <p class="meta">Fill in only the part for the kind you chose. Video files cannot be uploaded here: the document store keeps PDFs and images only, so link to a video kept elsewhere (for example the company's video library). Narrated videos and subtitles are not built yet.</p>
                <button type="submit" class="primary">Add the step</button>
            </form>
        </details>
    </div>

    <div class="card" id="quiz">
        <h2>Quiz ({{ $course->questions->count() }} {{ $course->questions->count() === 1 ? 'question' : 'questions' }})</h2>
        <p class="muted">Questions are shown in a new order at each attempt and graded here, never in the browser. A question counts only when exactly the right answers are chosen. Without a quiz, the course is complete once every step is done.</p>
        @if ($course->questions->isNotEmpty())
            <div class="scroll">
                <table>
                    <thead><tr><th>Question</th><th>Kind</th><th>Answers</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($course->questions as $question)
                            <tr>
                                <td>{{ $question->prompt }}</td>
                                <td>{{ $question->kindLabel() }}</td>
                                <td>
                                    @foreach ($question->options as $index => $option)
                                        {{ $index + 1 }}. {{ $option }}@if (in_array($index, $question->correct, true)) <span class="pill pill-green">Right</span>@endif<br>
                                    @endforeach
                                </td>
                                <td>
                                    <form method="POST" action="{{ route('hr.learning.questions.destroy', $question) }}" data-confirm="Remove this question?">
                                        @csrf @method('DELETE')
                                        <button type="submit">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <details class="hr-action" @if ($course->questions->isEmpty()) open @endif>
            <summary>Add a question</summary>
            <form method="POST" action="{{ route('hr.learning.questions.store', $course) }}">
                @csrf
                <div class="fields">
                    <div class="field">
                        <label for="q-kind">Kind</label>
                        <select id="q-kind" name="kind" required>
                            @foreach (\App\Models\HrCourseQuestion::KINDS as $kind => $label)
                                <option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field" style="flex:3"><label for="q-prompt">Question</label><input id="q-prompt" name="prompt" maxlength="500" required value="{{ old('prompt') }}"></div>
                </div>
                <div class="fields">
                    <div class="field" style="flex:2"><label for="q-options">Answers, one per line</label><textarea id="q-options" name="options" rows="4" maxlength="3000">{{ old('options') }}</textarea></div>
                    <div class="field"><label for="q-correct">Number of each right answer</label><input id="q-correct" name="correct" maxlength="60" placeholder="e.g. 2, or 1, 3" value="{{ old('correct') }}"></div>
                    <div class="field">
                        <label for="q-truth">True or false: the right answer</label>
                        <select id="q-truth" name="truth">
                            <option value="true" @selected(old('truth') !== 'false')>True</option>
                            <option value="false" @selected(old('truth') === 'false')>False</option>
                        </select>
                    </div>
                </div>
                <p class="meta">For a true or false question, only the question and the right answer are used.</p>
                <button type="submit" class="primary">Add the question</button>
            </form>
        </details>
    </div>

    <div class="card" id="details">
        <h2>Details</h2>
        <form method="POST" action="{{ route('hr.learning.courses.update', $course) }}">
            @csrf @method('PUT')
            @include('hr.learning._course-fields', ['course' => $course])
            <button type="submit" class="primary">Save</button>
        </form>
    </div>
</x-layouts.app>
