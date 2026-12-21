@php
    $progress = app(\App\Hr\Learning\Progress::class);
    $enrolled = $enrolment !== null;
    $isDone = $enrolment?->isDone() ?? false;
    $working = $enrolled && ! $isDone;
    $stepsDone = $course->steps->filter(fn ($step): bool => in_array($step->id, $done, true))->count();
    $allStepsDone = $stepsDone === $course->steps->count();
    $state = $enrolment?->state($today);
@endphp
<x-layouts.app title="{{ $course->title }}">
    @include('hr.partials.nav')
    <p><a href="{{ route('hr.learning.index') }}">Back to Learning</a></p>
    <h1>{{ $course->title }}</h1>
    @if ($course->summary)<p>{{ $course->summary }}</p>@endif
    <p>
        @if ($state)<span class="pill {{ \App\Models\HrCourseEnrolment::STATE_PILLS[$state] }}">{{ \App\Models\HrCourseEnrolment::STATE_LABELS[$state] }}</span>@endif
        @if ($course->mandatory)<span class="pill pill-red">Mandatory</span>@endif
        @if ($course->day_one)<span class="pill pill-blue">First week</span>@endif
        <span class="meta">
            {{ $course->steps->count() }} {{ $course->steps->count() === 1 ? 'step' : 'steps' }}@if ($questionCount > 0) and a quiz of {{ $questionCount }} {{ $questionCount === 1 ? 'question' : 'questions' }} (pass mark {{ $course->pass_mark }}%)@endif
            @if ($course->estimated_minutes) · about {{ $course->estimated_minutes }} minutes @endif
            @if ($enrolment?->due_on && ! $isDone) · due {{ $enrolment->due_on->format('j M Y') }} @endif
            · {{ $course->any_order ? 'Steps in any order' : 'Steps in order' }}
        </span>
    </p>
    @if ($manages)
        <p class="meta">You manage HR: <a href="{{ route('hr.learning.courses.edit', $course) }}">edit this course</a>.</p>
    @endif

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
        </ul>
    @endif

    @if ($isDone)
        <div class="card" id="certificate">
            <h2>Completed</h2>
            <p>You completed this course on {{ $enrolment->completed_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y') }}. Certificate number {{ $enrolment->certificate_code }}.</p>
            <p><a href="{{ route('hr.learning.certificate', $enrolment) }}">Download the certificate</a></p>
        </div>
    @elseif (! $enrolled && ! $manages)
        <div class="card">
            <p>Start the course to open its steps.</p>
            <form method="POST" action="{{ route('hr.learning.courses.enrol', $course) }}">
                @csrf
                <button type="submit" class="primary">Start this course</button>
            </form>
        </div>
    @endif

    <div class="card" id="steps">
        <h2>Steps @if ($enrolled)({{ $stepsDone }} of {{ $course->steps->count() }} done)@endif</h2>
        @if ($course->steps->isEmpty())
            <p class="muted">This course has no steps, only the quiz.</p>
        @endif
        @foreach ($course->steps as $step)
            @php
                $stepDone = in_array($step->id, $done, true);
                $visible = $manages || ($enrolled && $progress->isUnlocked($course, $course->steps, $done, $step));
            @endphp
            <details id="step-{{ $step->id }}" @if ($working && $visible && ! $stepDone) open @endif>
                <summary>
                    {{ $loop->iteration }}. {{ $step->title }}
                    <span class="pill pill-gray">{{ $step->kindLabel() }}</span>
                    @if ($stepDone)<span class="pill pill-green">Done</span>@elseif (! $visible)<span class="pill pill-gray">Locked</span>@endif
                </summary>
                @if (! $visible)
                    <p class="muted">{{ $enrolled ? 'Finish the steps before this one to open it.' : 'Start the course to open this step.' }}</p>
                @else
                    @if ($step->kind === 'text')
                        <div style="white-space:pre-line">{{ $step->body }}</div>
                    @elseif ($step->kind === 'slides')
                        @if ($step->document)
                            <p><a href="{{ route('hr.learning.steps.open', $step) }}" target="_blank" rel="noopener">Open the slides</a> <span class="meta">PDF, opens in a new tab</span></p>
                        @else
                            <p class="muted">The slides are missing. Ask HR.</p>
                        @endif
                    @elseif ($step->kind === 'video')
                        <p><a href="{{ $step->video_url }}" target="_blank" rel="noopener noreferrer">Watch the video</a> <span class="meta">Opens in a new tab</span></p>
                    @endif
                    @if ($working && ! $stepDone)
                        <form method="POST" action="{{ route('hr.learning.steps.done', $step) }}">
                            @csrf
                            <button type="submit" class="primary">Mark as done</button>
                        </form>
                    @endif
                @endif
            </details>
        @endforeach
    </div>

    @if ($questionCount > 0)
        <div class="card" id="quiz">
            <h2>Quiz</h2>
            <p class="muted">{{ $questionCount }} {{ $questionCount === 1 ? 'question' : 'questions' }}, in a new order each time. You pass with {{ $course->pass_mark }}% or more. {{ $course->max_attempts ? 'You have '.$course->max_attempts.' '.($course->max_attempts === 1 ? 'attempt' : 'attempts').'.' : 'There is no limit on attempts.' }}</p>
            @if ($working)
                @if (! $allStepsDone)
                    <p class="muted">Finish every step to open the quiz.</p>
                @elseif ($attemptsLeft['left'] === 0)
                    <p><span class="pill pill-red">No attempts left</span> Ask HR for help.</p>
                @else
                    <form method="POST" action="{{ route('hr.learning.quiz.start', $course) }}">
                        @csrf
                        <button type="submit" class="primary">{{ $attempts->isEmpty() ? 'Take the quiz' : 'Try again' }}</button>
                        @if ($attemptsLeft['left'] !== null)<span class="meta">{{ $attemptsLeft['left'] }} {{ $attemptsLeft['left'] === 1 ? 'attempt' : 'attempts' }} left</span>@endif
                    </form>
                @endif
            @endif
            @if ($attempts->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Attempt</th><th>Handed in</th><th>Score</th><th>Result</th></tr></thead>
                        <tbody>
                            @foreach ($attempts as $attempt)
                                <tr>
                                    <td>{{ $loop->iteration }}</td>
                                    <td>{{ $attempt->submitted_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y H:i') }}</td>
                                    <td>{{ $attempt->score_percent }}%</td>
                                    <td><span class="pill {{ $attempt->passed ? 'pill-green' : 'pill-red' }}">{{ $attempt->passed ? 'Passed' : 'Not passed' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif
</x-layouts.app>
