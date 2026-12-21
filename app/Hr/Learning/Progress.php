<?php

namespace App\Hr\Learning;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrCourse;
use App\Models\HrCourseAttempt;
use App\Models\HrCourseEnrolment;
use App\Models\HrCourseQuestion;
use App\Models\HrCourseStep;
use App\Models\HrCourseStepProgress;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A person working through a course: steps in order (or any order when the course allows it), then the quiz. The quiz
 * is graded here on the server, from the right answers the browser never sees. Passing, or finishing the last step
 * of a course without a quiz, completes the course and gives it a certificate with a code HR can check. Everything is
 * always done for the signed-in person; nobody takes a course for someone else.
 */
final class Progress
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly Courses $courses,
    ) {}

    /** The person's latest enrolment on this course, done or not. */
    public function latest(User $person, HrCourse $course): ?HrCourseEnrolment
    {
        return HrCourseEnrolment::query()->where('hr_course_id', $course->id)->where('user_id', $person->id)->latest('id')->first();
    }

    /** The person picks an optional course from the catalogue. */
    public function enrol(HrCourse $course, User $person): HrCourseEnrolment
    {
        if (! $course->isPublished() || ! $this->courses->isFor($course, $person)) {
            throw new LeaveDenied('This course is not open to you.');
        }

        $latest = $this->latest($person, $course);

        if ($latest !== null && ! $latest->isDone()) {
            return $latest;
        }

        if ($latest !== null) {
            throw new LeaveDenied('You have already completed this course.');
        }

        $enrolment = HrCourseEnrolment::query()->create([
            'hr_course_id' => $course->id,
            'user_id' => $person->id,
            'source' => 'self',
            'assigned_on' => LeaveDesk::today()->toDateString(),
            'started_at' => now(),
        ]);
        $this->audit->record('hr_course_enrolled', $person, 'hr_course', $course->id, null, ['enrolment_id' => $enrolment->id]);

        return $enrolment;
    }

    /** @return list<int> The steps done in this enrolment. */
    public function doneStepIds(HrCourseEnrolment $enrolment): array
    {
        return HrCourseStepProgress::query()->where('hr_course_enrolment_id', $enrolment->id)->pluck('hr_course_step_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Whether a step may be opened: always in a course taken in any order, otherwise once every step before it is done.
     *
     * @param  Collection<int, HrCourseStep>  $steps  The course's steps, in order.
     * @param  list<int>  $done
     */
    public function isUnlocked(HrCourse $course, Collection $steps, array $done, HrCourseStep $step): bool
    {
        if ($course->any_order) {
            return true;
        }

        foreach ($steps as $each) {
            if ($each->id === $step->id) {
                return true;
            }

            if (! in_array($each->id, $done, true)) {
                return false;
            }
        }

        return false;
    }

    public function markDone(?HrCourseEnrolment $enrolment, HrCourseStep $step, User $person): void
    {
        $this->assertOwnOpen($enrolment, $person);

        if ($step->hr_course_id !== $enrolment->hr_course_id) {
            throw new LeaveDenied('This step belongs to another course.');
        }

        $course = $enrolment->course;
        $steps = $course->steps()->get();
        $done = $this->doneStepIds($enrolment);

        if (! $this->isUnlocked($course, $steps, $done, $step)) {
            throw new LeaveDenied('Finish the steps before this one first.');
        }

        HrCourseStepProgress::query()->insertOrIgnore([
            'hr_course_enrolment_id' => $enrolment->id,
            'hr_course_step_id' => $step->id,
            'done_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($enrolment->started_at === null) {
            $enrolment->update(['started_at' => now()]);
        }

        $this->audit->record('hr_course_step_done', $person, 'hr_course', $course->id, null, ['enrolment_id' => $enrolment->id, 'step_id' => $step->id]);

        $allDone = $steps->every(fn (HrCourseStep $each): bool => $each->id === $step->id || in_array($each->id, $done, true));

        if ($allDone && ! $course->questions()->exists()) {
            $this->complete($enrolment, $person);
        }
    }

    /** How many quiz attempts are handed in, and how many are left (null: no limit). @return array{used: int, left: int|null} */
    public function attemptsLeft(HrCourseEnrolment $enrolment, HrCourse $course): array
    {
        $used = HrCourseAttempt::query()->where('hr_course_enrolment_id', $enrolment->id)->whereNotNull('submitted_at')->count();

        return ['used' => $used, 'left' => $course->max_attempts === null ? null : max(0, $course->max_attempts - $used)];
    }

    /**
     * Starts a quiz attempt with the questions in a fresh order, or returns the one still open. The enrolment row is
     * locked first and the open attempt and the attempts used are read again inside the lock, so two requests at once
     * cannot open two attempts or go past the limit.
     */
    public function startAttempt(?HrCourseEnrolment $enrolment, User $person): HrCourseAttempt
    {
        $this->assertOwnOpen($enrolment, $person);

        return DB::transaction(function () use ($enrolment, $person): HrCourseAttempt {
            $locked = HrCourseEnrolment::query()->lockForUpdate()->find($enrolment->id);
            $this->assertOwnOpen($locked, $person);
            $course = $locked->course;

            $open = HrCourseAttempt::query()->where('hr_course_enrolment_id', $locked->id)->whereNull('submitted_at')->first();
            if ($open !== null) {
                return $open;
            }

            $questions = $course->questions()->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if ($questions === []) {
                throw new LeaveDenied('This course has no quiz.');
            }

            $stepIds = $course->steps()->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if (array_diff($stepIds, $this->doneStepIds($locked)) !== []) {
                throw new LeaveDenied('Finish every step before taking the quiz.');
            }

            if ($this->attemptsLeft($locked, $course)['left'] === 0) {
                throw new LeaveDenied('You have used every attempt this course allows. Ask HR for help.');
            }

            shuffle($questions);

            $attempt = HrCourseAttempt::query()->create([
                'hr_course_enrolment_id' => $locked->id,
                'hr_course_id' => $course->id,
                'user_id' => $person->id,
                'question_order' => $questions,
            ]);

            if ($locked->started_at === null) {
                $locked->update(['started_at' => now()]);
            }

            return $attempt;
        });
    }

    /**
     * The questions of an attempt in its own order, for the quiz form. Only what the form needs is returned: the
     * right answers stay here.
     *
     * @return list<array{id: int, kind: string, prompt: string, options: list<string>}>
     */
    public function questionsFor(HrCourseAttempt $attempt): array
    {
        $questions = HrCourseQuestion::query()->whereIn('id', $attempt->question_order)->get()->keyBy('id');

        return collect($attempt->question_order)
            ->filter(fn (int $id): bool => $questions->has($id))
            ->map(fn (int $id): array => [
                'id' => $id,
                'kind' => $questions[$id]->kind,
                'prompt' => $questions[$id]->prompt,
                'options' => array_values($questions[$id]->options),
            ])->values()->all();
    }

    /**
     * Grades a handed-in attempt. A question counts as right only when exactly the right answers are chosen. An attempt
     * is handed in once: the row is locked and checked again before the score is written, so a second submit is refused
     * and leaves the first score alone.
     *
     * @param  array<int|string, mixed>  $answers  By question id: one option position, or a list of them.
     */
    public function submit(HrCourseAttempt $attempt, array $answers, User $person): HrCourseAttempt
    {
        $enrolment = $attempt->enrolment;

        if ($attempt->user_id !== $person->id) {
            throw new LeaveDenied('This quiz belongs to someone else.');
        }

        if ($attempt->isSubmitted()) {
            throw new LeaveDenied('This attempt was already handed in.');
        }

        $this->assertOwnOpen($enrolment, $person);

        $questions = HrCourseQuestion::query()->whereIn('id', $attempt->question_order)->get();
        if ($questions->isEmpty()) {
            throw new LeaveDenied('This quiz has no questions any more. Ask HR for help.');
        }

        $given = [];
        $right = 0;

        foreach ($questions as $question) {
            $chosen = collect((array) ($answers[$question->id] ?? []))
                ->filter(fn ($value): bool => is_scalar($value) && ctype_digit((string) $value))
                ->map(fn ($value): int => (int) $value)
                ->filter(fn (int $value): bool => $value < count($question->options))
                ->unique()->sort()->values()->all();

            if ($question->kind !== 'multiple') {
                $chosen = array_slice($chosen, 0, 1);
            }

            $given[(string) $question->id] = $chosen;
            $correct = collect($question->correct)->map(fn ($value): int => (int) $value)->sort()->values()->all();

            if ($chosen === $correct) {
                $right++;
            }
        }

        $score = (int) floor($right * 100 / $questions->count());
        $course = $enrolment->course;
        $passed = $score >= $course->pass_mark;

        DB::transaction(function () use ($attempt, $given, $score, $passed, $enrolment, $person): void {
            $fresh = HrCourseAttempt::query()->lockForUpdate()->find($attempt->id);
            if ($fresh === null || $fresh->isSubmitted()) {
                throw new LeaveDenied('This attempt was already handed in.');
            }

            $attempt->update(['answers' => $given, 'score_percent' => $score, 'passed' => $passed, 'submitted_at' => now()]);

            if ($passed) {
                $this->complete($enrolment, $person);
            }
        });

        $this->audit->record('hr_course_quiz_submitted', $person, 'hr_course', $course->id, null, ['attempt_id' => $attempt->id, 'score' => $score, 'passed' => $passed]);

        return $attempt;
    }

    /** The person downloads their own certificate; HR downloads those of the people it looks after. Only a completed course has one. */
    public function canDownloadCertificate(User $actor, HrCourseEnrolment $enrolment): bool
    {
        return $enrolment->isDone() && $enrolment->certificate_code !== null
            && ($enrolment->user_id === $actor->id || ($enrolment->user !== null && $this->access->managesPerson($actor, $enrolment->user)));
    }

    /** The completed enrolment a certificate code belongs to, however it was typed. Checked by HR only. */
    public function verify(string $code): ?HrCourseEnrolment
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');

        return $code === '' ? null : HrCourseEnrolment::query()->where('certificate_code', $code)->whereNotNull('completed_at')
            ->with('user:id,name', 'course:id,title')->first();
    }

    public function certificate(HrCourseEnrolment $enrolment): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.learning.certificate', [
            'enrolment' => $enrolment,
            'organization' => app(Branding::class)->organisationName(),
        ])->render());
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function complete(HrCourseEnrolment $enrolment, User $person): void
    {
        if ($enrolment->isDone()) {
            return;
        }

        do {
            $code = strtoupper(Str::random(12));
        } while (HrCourseEnrolment::query()->where('certificate_code', $code)->exists());

        $enrolment->update(['completed_at' => now(), 'certificate_code' => $code, 'started_at' => $enrolment->started_at ?? now()]);
        $this->audit->record('hr_course_completed', $person, 'hr_course', $enrolment->hr_course_id, null, ['enrolment_id' => $enrolment->id, 'certificate_code' => $code]);
    }

    private function assertOwnOpen(?HrCourseEnrolment $enrolment, User $person): void
    {
        if ($enrolment === null || $enrolment->user_id !== $person->id) {
            throw new LeaveDenied('This course is not given to you.');
        }

        if ($enrolment->isDone()) {
            throw new LeaveDenied('You have already completed this course.');
        }

        if (! $enrolment->course?->isPublished()) {
            throw new LeaveDenied('This course is not open at the moment.');
        }
    }
}
