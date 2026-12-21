<?php

namespace App\Http\Controllers\Hr;

use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Hr\HrAccess;
use App\Hr\Learning\Assignments;
use App\Hr\Learning\Courses;
use App\Hr\Learning\LearningReports;
use App\Hr\Learning\Progress;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Policies\Audience;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrCourse;
use App\Models\HrCourseAttempt;
use App\Models\HrCourseEnrolment;
use App\Models\HrCourseQuestion;
use App\Models\HrCourseStep;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Learning. Everyone takes the courses given to them and picks optional ones from the catalogue; a manager sees their
 * direct reports' completion; HR builds courses, reads the reports and checks certificates. A course for the whole
 * group is kept by group HR; one for a company or country by HR covering it, and the reports show only the learners
 * the HR person looks after.
 */
class LearningController extends Controller
{
    public function __construct(
        private readonly Courses $courses,
        private readonly Progress $progress,
        private readonly Assignments $assignments,
        private readonly LearningReports $reports,
        private readonly Audience $audience,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $manages = $this->access->manages($user);
        $today = LeaveDesk::today();

        $mine = HrCourseEnrolment::query()->where('user_id', $user->id)
            ->whereHas('course', fn ($courses) => $courses->where('status', HrCourse::PUBLISHED))
            ->with('course')->orderByDesc('id')->get();
        $latest = $mine->unique('hr_course_id');
        $data = [
            'today' => $today,
            'manages' => $manages,
            'open' => $latest->reject(fn (HrCourseEnrolment $enrolment): bool => $enrolment->isDone())
                ->sortBy(fn (HrCourseEnrolment $enrolment): string => $enrolment->due_on?->toDateString() ?? '9999')->values(),
            'done' => $mine->filter(fn (HrCourseEnrolment $enrolment): bool => $enrolment->isDone())->values(),
            'catalogue' => $this->courses->catalogue($user, $mine->pluck('hr_course_id')->unique()->values()->all())
                ->reject(fn (HrCourse $course): bool => $course->mandatory)->values(),
            'team' => $this->reports->team($user),
        ];

        if ($manages) {
            $check = trim((string) $request->query('check', ''));
            $data += [
                'courses' => $this->audience->constrainManaged(HrCourse::query(), $user)->with('department:id,name')->withCount(['steps', 'questions'])
                    ->orderByRaw("case when status = 'published' then 0 else 1 end")->orderBy('title')->get(),
                'report' => $this->reports->build($today, $this->access->managed($user)),
                'choices' => $this->choicesFor($user),
                'departments' => Department::query()->active()->orderBy('name')->get(['id', 'name']),
                'check' => $check,
                'checked' => $check === '' ? null : $this->verifiedFor($user, $check),
            ];
        }

        return view('hr.learning.index', $data);
    }

    public function show(Request $request, HrCourse $course): View
    {
        $user = $request->user();
        abort_unless($course->isPublished() || $this->courses->manages($user, $course), 404);
        abort_unless($this->courses->canOpen($user, $course), 403);

        $course->load(['steps.document']);
        $enrolment = $this->progress->latest($user, $course);
        $attempts = $enrolment === null ? collect() : HrCourseAttempt::query()->where('hr_course_enrolment_id', $enrolment->id)->whereNotNull('submitted_at')->orderBy('id')->get();

        return view('hr.learning.course', [
            'course' => $course,
            'enrolment' => $enrolment,
            'done' => $enrolment === null ? [] : $this->progress->doneStepIds($enrolment),
            'attempts' => $attempts,
            'attemptsLeft' => $enrolment === null ? null : $this->progress->attemptsLeft($enrolment, $course),
            'questionCount' => $course->questions()->count(),
            'manages' => $this->courses->manages($user, $course),
            'today' => LeaveDesk::today(),
        ]);
    }

    public function enrol(Request $request, HrCourse $course): RedirectResponse
    {
        try {
            $this->progress->enrol($course, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.learning.index')->with('hr_error', $denied->getMessage());
        }

        return $this->toCourse($course)->with('hr_status', 'You have started '.$course->title.'.');
    }

    public function done(Request $request, HrCourseStep $step): RedirectResponse
    {
        $course = HrCourse::query()->findOrFail($step->hr_course_id);

        try {
            $this->progress->markDone($this->enrolmentOf($request->user(), $course), $step, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toCourse($course)->with('hr_error', $denied->getMessage());
        }

        $enrolment = $this->progress->latest($request->user(), $course);

        return $this->toCourse($course, $enrolment?->isDone() ? 'certificate' : 'step-'.$step->id)
            ->with('hr_status', $enrolment?->isDone() ? 'Well done. You have completed '.$course->title.' and your certificate is ready.' : 'Marked as done.');
    }

    public function open(Request $request, HrCourseStep $step, DocumentStore $documents): StreamedResponse
    {
        $user = $request->user();
        $course = HrCourse::query()->findOrFail($step->hr_course_id);
        $document = $step->document;
        abort_if($document === null, 404);
        Gate::authorize('view-document', $document);

        if (! $this->courses->manages($user, $course)) {
            $enrolment = $this->enrolmentOf($user, $course);
            abort_if($enrolment === null || ! $this->progress->isUnlocked($course, $course->steps()->get(), $this->progress->doneStepIds($enrolment), $step), 403);
        }

        return $documents->inline($document, $user);
    }

    public function startQuiz(Request $request, HrCourse $course): RedirectResponse
    {
        try {
            $attempt = $this->progress->startAttempt($this->enrolmentOf($request->user(), $course), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toCourse($course, 'quiz')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.learning.attempts.show', $attempt);
    }

    public function attempt(Request $request, HrCourseAttempt $attempt): View|RedirectResponse
    {
        abort_unless($attempt->user_id === $request->user()->id, 403);

        if ($attempt->isSubmitted()) {
            return redirect()->to(route('hr.learning.courses.show', $attempt->hr_course_id).'#quiz');
        }

        return view('hr.learning.quiz', [
            'attempt' => $attempt,
            'course' => HrCourse::query()->findOrFail($attempt->hr_course_id),
            'questions' => $this->progress->questionsFor($attempt),
        ]);
    }

    public function submit(Request $request, HrCourseAttempt $attempt): RedirectResponse
    {
        abort_unless($attempt->user_id === $request->user()->id, 403);
        $answers = $request->validate(['answers' => ['nullable', 'array']])['answers'] ?? [];
        $course = HrCourse::query()->findOrFail($attempt->hr_course_id);

        try {
            $attempt = $this->progress->submit($attempt, $answers, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toCourse($course, 'quiz')->with('hr_error', $denied->getMessage());
        }

        return $this->toCourse($course, $attempt->passed ? 'certificate' : 'quiz')->with($attempt->passed ? 'hr_status' : 'hr_error', $attempt->passed
            ? 'You passed with '.$attempt->score_percent.'%. You have completed '.$course->title.' and your certificate is ready.'
            : 'You scored '.$attempt->score_percent.'%. The pass mark is '.$course->pass_mark.'%.');
    }

    public function certificate(Request $request, HrCourseEnrolment $enrolment): Response
    {
        abort_unless($this->progress->canDownloadCertificate($request->user(), $enrolment), 403);
        $enrolment->load('user:id,name', 'course:id,title,estimated_minutes');

        return response($this->progress->certificate($enrolment), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificate-'.Str::slug($enrolment->course?->title ?? 'course').'-'.Str::slug($enrolment->user?->name ?? 'person').'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        try {
            $course = $this->courses->create($request->validate($this->rules(), Audience::GRADE_MESSAGES), $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.learning.index')->with('hr_error', $denied->getMessage())->withInput();
        }

        return redirect()->route('hr.learning.courses.edit', $course)->with('hr_status', $course->title.' is saved as a draft. Add its steps and quiz, then publish it.');
    }

    public function edit(Request $request, HrCourse $course): View
    {
        $this->authorizeCourse($request, $course);
        $course->load(['steps.document', 'questions', 'department:id,name']);
        $choices = $this->choicesFor($request->user());

        return view('hr.learning.edit', [
            'course' => $course,
            'choices' => $choices,
            'audienceText' => $this->courses->describeAudience($course, $this->audience->choices()),
            'audienceCount' => $this->courses->audienceQuery($course)->count(),
            'departments' => Department::query()->active()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, HrCourse $course): RedirectResponse
    {
        $this->authorizeCourse($request, $course);

        try {
            $this->courses->change($course, $request->validate($this->rules(), Audience::GRADE_MESSAGES), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toEdit($course, 'details')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->toEdit($course, 'details')->with('hr_status', $course->title.' is saved.');
    }

    public function status(Request $request, HrCourse $course): RedirectResponse
    {
        $this->authorizeCourse($request, $course);
        $status = $request->validate(['status' => ['required', Rule::in([HrCourse::DRAFT, HrCourse::PUBLISHED])]])['status'];

        try {
            $this->courses->setStatus($course, $status, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toEdit($course)->with('hr_error', $denied->getMessage());
        }

        if ($status === HrCourse::DRAFT) {
            return $this->toEdit($course)->with('hr_status', $course->title.' is back to draft. Staff no longer see it.');
        }

        $given = $this->assignments->assign($course, LeaveDesk::today());

        return $this->toEdit($course)->with('hr_status', $course->title.' is published.'.($given > 0 ? ' It was given to '.$given.' '.($given === 1 ? 'person' : 'people').', who are told in the bell.' : ''));
    }

    public function storeStep(Request $request, HrCourse $course): RedirectResponse
    {
        $this->authorizeCourse($request, $course);
        $input = $request->validate([
            'kind' => ['required', Rule::in(array_keys(HrCourseStep::KINDS))],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required_if:kind,text', 'nullable', 'string', 'max:20000'],
            'video_url' => ['required_if:kind,video', 'nullable', 'url:https', 'max:500'],
            'pdf' => ['required_if:kind,slides', 'nullable', 'file', 'mimes:pdf', 'max:'.(int) (Courses::MAX_SLIDE_BYTES / 1024)],
        ], [
            'video_url.url' => 'The video link must be a full https:// address.',
        ]);

        try {
            $this->courses->addStep($course, $input, $request->user(), $request->file('pdf'));
        } catch (InvalidDocument|LeaveDenied $refused) {
            return $this->toEdit($course, 'steps')->with('hr_error', 'The step was not added: '.$refused->getMessage())->withInput();
        }

        return $this->toEdit($course, 'steps')->with('hr_status', 'The step is added.');
    }

    public function moveStep(Request $request, HrCourseStep $step): RedirectResponse
    {
        $this->authorizeCourse($request, $step->hr_course_id);
        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $this->courses->moveStep($step, $direction, $request->user());

        return redirect()->to(route('hr.learning.courses.edit', $step->hr_course_id).'#steps');
    }

    public function destroyStep(Request $request, HrCourseStep $step): RedirectResponse
    {
        $this->authorizeCourse($request, $step->hr_course_id);
        $this->courses->removeStep($step, $request->user());

        return redirect()->to(route('hr.learning.courses.edit', $step->hr_course_id).'#steps')->with('hr_status', 'The step is removed.');
    }

    public function storeQuestion(Request $request, HrCourse $course): RedirectResponse
    {
        $this->authorizeCourse($request, $course);
        $input = $request->validate([
            'kind' => ['required', Rule::in(array_keys(HrCourseQuestion::KINDS))],
            'prompt' => ['required', 'string', 'max:500'],
            'options' => ['nullable', 'string', 'max:3000'],
            'correct' => ['nullable', 'string', 'max:60'],
            'truth' => ['nullable', Rule::in(['true', 'false'])],
        ]);

        try {
            $this->courses->addQuestion($course, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->toEdit($course, 'quiz')->with('hr_error', 'The question was not added: '.$denied->getMessage())->withInput();
        }

        return $this->toEdit($course, 'quiz')->with('hr_status', 'The question is added.');
    }

    public function destroyQuestion(Request $request, HrCourseQuestion $question): RedirectResponse
    {
        $this->authorizeCourse($request, $question->hr_course_id);
        $this->courses->removeQuestion($question, $request->user());

        return redirect()->to(route('hr.learning.courses.edit', $question->hr_course_id).'#quiz')->with('hr_status', 'The question is removed.');
    }

    /** A certificate checked by HR, found only when it belongs to someone the HR person looks after. */
    private function verifiedFor(User $user, string $code): ?HrCourseEnrolment
    {
        $found = $this->progress->verify($code);

        return $found?->user !== null && $this->access->managesPerson($user, $found->user) ? $found : null;
    }

    /** Only the HR people who keep a course change it: group HR for a group course, HR covering its company or country. */
    private function authorizeCourse(Request $request, HrCourse|int $course): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        $course = $course instanceof HrCourse ? $course : HrCourse::query()->findOrFail($course);
        abort_unless($this->courses->manages($request->user(), $course), 403, 'This course is kept by the HR people of another part of the group.');
    }

    /**
     * @return array{companies: array<int, string>, grades: array<int, string>, countries: list<string>}
     */
    private function choicesFor(User $user): array
    {
        return $this->audience->choicesFor($user);
    }

    /** The person's latest enrolment on the course, or null when they have none. */
    private function enrolmentOf(User $user, HrCourse $course): ?HrCourseEnrolment
    {
        $enrolment = $this->progress->latest($user, $course);
        $enrolment?->setRelation('course', $course);

        return $enrolment;
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        $choices = $this->audience->choices();

        return [
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['nullable', 'string', 'max:500'],
            'estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:6000'],
            'mandatory' => ['nullable', 'boolean'],
            'day_one' => ['nullable', 'boolean'],
            'any_order' => ['nullable', 'boolean'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'country_code' => ['nullable', 'string', Rule::in($choices['countries'])],
            'company_id' => ['nullable', 'integer', Rule::in(array_keys($choices['companies']))],
            ...Audience::gradeRules($choices),
            'renew_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'pass_mark' => ['required', 'integer', 'min:1', 'max:100'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    private function toCourse(HrCourse|int $course, string $anchor = 'steps'): RedirectResponse
    {
        return redirect()->to(route('hr.learning.courses.show', $course).'#'.$anchor);
    }

    private function toEdit(HrCourse $course, string $anchor = 'top'): RedirectResponse
    {
        return redirect()->to(route('hr.learning.courses.edit', $course).'#'.$anchor);
    }
}
