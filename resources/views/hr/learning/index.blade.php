<x-layouts.app title="Learning">
    @include('hr.partials.nav')
    <h1>Learning</h1>
    <p class="muted">The courses given to you, the ones you can choose yourself, and your certificates.</p>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif
    @if (session('hr_error'))
        <ul class="errors" role="alert">
            @if (session('hr_error'))<li>{{ session('hr_error') }}</li>@endif
        </ul>
    @endif

    <div class="card" id="mine">
        <h2>My courses ({{ $open->count() }} to do)</h2>
        @if ($open->isEmpty())
            <p class="muted">Nothing to do. Courses given to you appear here, with the date to finish them by.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Course</th><th>Why</th><th>Given on</th><th>Due</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($open as $enrolment)
                            @php $state = $enrolment->state($today); @endphp
                            <tr>
                                <td>{{ $enrolment->course->title }}@if ($enrolment->course->summary)<br><span class="meta">{{ $enrolment->course->summary }}</span>@endif</td>
                                <td>{{ \App\Models\HrCourseEnrolment::SOURCES[$enrolment->source] ?? $enrolment->source }}</td>
                                <td>{{ $enrolment->assigned_on->format('j M Y') }}</td>
                                <td>{{ $enrolment->due_on?->format('j M Y') ?? '—' }}</td>
                                <td><span class="pill {{ \App\Models\HrCourseEnrolment::STATE_PILLS[$state] }}">{{ \App\Models\HrCourseEnrolment::STATE_LABELS[$state] }}</span></td>
                                <td><a href="{{ route('hr.learning.courses.show', $enrolment->course) }}">{{ $state === 'assigned' ? 'Start' : 'Continue' }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="certificates">
        <h2>Done and certificates ({{ $done->count() }})</h2>
        @if ($done->isEmpty())
            <p class="muted">You have not completed a course yet.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Course</th><th>Completed on</th><th>Certificate number</th><th>Certificate</th></tr></thead>
                    <tbody>
                        @foreach ($done as $enrolment)
                            <tr>
                                <td>{{ $enrolment->course->title }}</td>
                                <td>{{ $enrolment->completed_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y') }}</td>
                                <td>{{ $enrolment->certificate_code }}</td>
                                <td><a href="{{ route('hr.learning.certificate', $enrolment) }}">Download</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card" id="catalogue">
        <h2>Catalogue ({{ $catalogue->count() }})</h2>
        @if ($catalogue->isEmpty())
            <p class="muted">No optional course is open to you at the moment.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Course</th><th>Steps</th><th>About</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($catalogue as $course)
                            <tr>
                                <td>{{ $course->title }}@if ($course->summary)<br><span class="meta">{{ $course->summary }}</span>@endif</td>
                                <td>{{ $course->steps_count }}</td>
                                <td>{{ $course->estimated_minutes ? $course->estimated_minutes.' minutes' : '—' }}</td>
                                <td>
                                    <form method="POST" action="{{ route('hr.learning.courses.enrol', $course) }}">
                                        @csrf
                                        <button type="submit">Start this course</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($team->isNotEmpty())
        <div class="card" id="team">
            <h2>My team and their courses</h2>
            <p class="muted">The courses of the people who report to you: whether they are done and when. Quiz answers and scores stay private.</p>
            <div class="scroll">
                <table>
                    <thead><tr><th>Person</th><th>Course</th><th>Due</th><th>Status</th><th>Completed on</th></tr></thead>
                    <tbody>
                        @foreach ($team as $enrolment)
                            @php $state = $enrolment->state($today); @endphp
                            <tr>
                                <td>{{ $enrolment->user?->name }}</td>
                                <td>{{ $enrolment->course?->title }}</td>
                                <td>{{ $enrolment->due_on?->format('j M Y') ?? '—' }}</td>
                                <td><span class="pill {{ \App\Models\HrCourseEnrolment::STATE_PILLS[$state] }}">{{ \App\Models\HrCourseEnrolment::STATE_LABELS[$state] }}</span></td>
                                <td>{{ $enrolment->completed_at?->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($manages)
        <div class="card" id="builder">
            <h2>Courses ({{ $courses->count() }})</h2>
            <p class="muted">Build a course from steps and a quiz, then publish it. Only HR sees this part of the page. Staff never see a draft.</p>
            @if ($courses->isNotEmpty())
                <div class="scroll">
                    <table>
                        <thead><tr><th>Course</th><th>Status</th><th>Kind</th><th>For</th><th>Steps</th><th>Questions</th><th>Renewal</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($courses as $course)
                                <tr>
                                    <td>{{ $course->title }}</td>
                                    <td><span class="pill {{ $course->isPublished() ? 'pill-green' : 'pill-gray' }}">{{ $course->isPublished() ? 'Published' : 'Draft' }}</span></td>
                                    <td>{{ implode(', ', array_filter([$course->mandatory ? 'Mandatory' : null, $course->day_one ? 'First week' : null])) ?: 'Optional' }}</td>
                                    <td>{{ ucfirst(app(\App\Hr\Learning\Courses::class)->describeAudience($course, $choices)) }}</td>
                                    <td>{{ $course->steps_count }}</td>
                                    <td>{{ $course->questions_count }}</td>
                                    <td>{{ $course->renew_months ? 'Every '.$course->renew_months.' months' : '—' }}</td>
                                    <td><a href="{{ route('hr.learning.courses.edit', $course) }}">Edit</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <details class="hr-action" @if ($courses->isEmpty() || $errors->any()) open @endif>
                <summary>Add a course</summary>
                <form method="POST" action="{{ route('hr.learning.courses.store') }}">
                    @csrf
                    @include('hr.learning._course-fields', ['course' => null])
                    <button type="submit" class="primary">Save as a draft</button>
                </form>
            </details>
        </div>

        <div class="card" id="check">
            <h2>Check a certificate</h2>
            <p class="muted">Type the certificate number printed on a course certificate. Certificates are checked here only, by HR.</p>
            <form method="GET" action="{{ route('hr.learning.index') }}#check" class="row">
                <input name="check" value="{{ $check }}" maxlength="40" aria-label="Certificate number" style="max-width:260px">
                <button type="submit">Check</button>
            </form>
            @if ($check !== '')
                @if ($checked)
                    <p><span class="pill pill-green">Genuine</span> {{ $checked->user?->name }} completed {{ $checked->course?->title }} on {{ $checked->completed_at->timezone(\App\Hr\WorkingCalendar::TIMEZONE)->format('j M Y') }}.</p>
                @else
                    <p><span class="pill pill-red">Not found</span> No completed course has this certificate number.</p>
                @endif
            @endif
        </div>

        <div class="card" id="reports">
            <h2>Completion by course</h2>
            @if ($report['byCourse'] === [])
                <p class="muted">No course has been given to anyone yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Course</th><th>People</th><th>Done</th><th>In progress</th><th>Overdue</th><th>Done %</th></tr></thead>
                        <tbody>
                            @foreach ($report['byCourse'] as $row)
                                <tr><td>{{ $row['course']->title }}</td><td>{{ $row['assigned'] }}</td><td>{{ $row['done'] }}</td><td>{{ $row['in_progress'] }}</td><td>{{ $row['overdue'] }}</td><td>{{ $row['percent'] }}%</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h2>Completion by department</h2>
            @if ($report['byDepartment'] === [])
                <p class="muted">Nothing to show yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Department</th><th>Courses given</th><th>Done</th><th>Overdue</th><th>Done %</th></tr></thead>
                        <tbody>
                            @foreach ($report['byDepartment'] as $row)
                                <tr><td>{{ $row['department'] }}</td><td>{{ $row['assigned'] }}</td><td>{{ $row['done'] }}</td><td>{{ $row['overdue'] }}</td><td>{{ $row['percent'] }}%</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h2 id="overdue">Overdue ({{ count($report['overdue']) }})</h2>
            @if ($report['overdue'] === [])
                <p class="muted">Nobody is overdue.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Person</th><th>Department</th><th>Course</th><th>Due</th><th>Days overdue</th></tr></thead>
                        <tbody>
                            @foreach ($report['overdue'] as $row)
                                <tr>
                                    <td>{{ $row['enrolment']->user?->name }}</td>
                                    <td>{{ $row['enrolment']->user?->department?->name ?? '—' }}</td>
                                    <td>{{ $row['enrolment']->course?->title }}</td>
                                    <td>{{ $row['enrolment']->due_on->format('j M Y') }}</td>
                                    <td>{{ $row['days'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h2>Quiz pass rates</h2>
            @if ($report['quiz'] === [])
                <p class="muted">No quiz has been handed in yet.</p>
            @else
                <div class="scroll">
                    <table>
                        <thead><tr><th>Course</th><th>Attempts</th><th>Passed attempts</th><th>Pass rate</th><th>Average score</th><th>People passed</th></tr></thead>
                        <tbody>
                            @foreach ($report['quiz'] as $row)
                                <tr><td>{{ $row['course']->title }}</td><td>{{ $row['attempts'] }}</td><td>{{ $row['passed_attempts'] }}</td><td>{{ $row['rate'] }}%</td><td>{{ $row['average'] }}%</td><td>{{ $row['people_passed'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif
</x-layouts.app>
