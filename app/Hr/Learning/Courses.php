<?php

namespace App\Hr\Learning;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Documents\MalwareScanner;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Policies\Audience;
use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\HrCourseQuestion;
use App\Models\HrCourseStep;
use App\Models\User;
use App\Team\Departments;
use finfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The course builder and who sees which course. HR builds a course from steps (a slide deck as PDF, a text page, a
 * link to a video) and a quiz, and publishes it. Staff see only published courses addressed to them, or a course
 * they were already given. Video files are not uploaded: the private document store takes PDF and images only, up to
 * its own size limit, and reads each file into memory, so a video step is a link.
 */
final class Courses
{
    /** The largest slide deck accepted. */
    public const MAX_SLIDE_BYTES = 20 * 1024 * 1024;

    /** @var Collection<int, User>|null */
    private ?Collection $staff = null;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
        private readonly HrAccess $access,
        private readonly Audience $audience,
    ) {}

    /**
     * @param  array<string, mixed>  $input  Validated by the controller.
     *
     * @throws LeaveDenied when the audience is outside the people the actor looks after
     */
    public function create(array $input, User $actor): HrCourse
    {
        $this->assertAudience($input, $actor);
        $course = HrCourse::query()->create($this->details($input) + ['status' => HrCourse::DRAFT, 'created_by' => $actor->id]);
        $this->audit->record('hr_course_created', $actor, 'hr_course', $course->id, null, $this->facts($course));

        return $course;
    }

    /**
     * @param  array<string, mixed>  $input  Validated by the controller.
     *
     * @throws LeaveDenied when the audience is outside the people the actor looks after
     */
    public function change(HrCourse $course, array $input, User $actor): HrCourse
    {
        $this->assertAudience($input, $actor);
        $before = $this->facts($course);
        $course->update($this->details($input));
        $this->audit->record('hr_course_changed', $actor, 'hr_course', $course->id, $before, $this->facts($course));

        return $course;
    }

    /** Publishes a course, or takes it back to draft. A course is published only with something to learn in it. */
    public function setStatus(HrCourse $course, string $status, User $actor): HrCourse
    {
        if ($status === HrCourse::PUBLISHED && ! $course->steps()->exists() && ! $course->questions()->exists()) {
            throw new LeaveDenied('Add at least one step or question before publishing the course.');
        }

        $before = $course->status;
        $course->update(['status' => $status]);
        $this->audit->record($status === HrCourse::PUBLISHED ? 'hr_course_published' : 'hr_course_unpublished', $actor, 'hr_course', $course->id, ['status' => $before], ['status' => $status]);

        return $course;
    }

    /**
     * @param  array<string, mixed>  $input  Validated by the controller.
     *
     * @throws InvalidDocument|LeaveDenied when the slide deck is refused; nothing is kept then.
     */
    public function addStep(HrCourse $course, array $input, User $actor, ?UploadedFile $pdf = null): HrCourseStep
    {
        if ($input['kind'] === 'slides' && $pdf === null) {
            throw new LeaveDenied('Upload the slide deck as a PDF.');
        }

        return DB::transaction(function () use ($course, $input, $actor, $pdf): HrCourseStep {
            $step = $course->steps()->create([
                'position' => (int) $course->steps()->max('position') + 1,
                'kind' => $input['kind'],
                'title' => trim((string) $input['title']),
                'body' => $input['kind'] === 'text' ? trim((string) ($input['body'] ?? '')) : null,
                'video_url' => $input['kind'] === 'video' ? trim((string) ($input['video_url'] ?? '')) : null,
            ]);

            if ($input['kind'] === 'slides' && $pdf !== null) {
                $step->update(['document_id' => $this->storeSlides($step, $pdf, $actor)]);
            }

            $this->audit->record('hr_course_step_added', $actor, 'hr_course', $course->id, null, ['step_id' => $step->id, 'kind' => $step->kind, 'title' => $step->title]);

            return $step;
        });
    }

    public function removeStep(HrCourseStep $step, User $actor): void
    {
        $this->audit->record('hr_course_step_removed', $actor, 'hr_course', $step->hr_course_id, ['step_id' => $step->id, 'kind' => $step->kind, 'title' => $step->title]);
        $step->delete();
    }

    /** Moves a step one place up or down. */
    public function moveStep(HrCourseStep $step, string $direction, User $actor): void
    {
        $steps = HrCourseStep::query()->where('hr_course_id', $step->hr_course_id)->orderBy('position')->orderBy('id')->get()->values();
        $index = $steps->search(fn (HrCourseStep $candidate): bool => $candidate->id === $step->id);
        $swap = $direction === 'up' ? $index - 1 : $index + 1;

        if ($index === false || $swap < 0 || $swap >= $steps->count()) {
            return;
        }

        $ordered = $steps->all();
        [$ordered[$index], $ordered[$swap]] = [$ordered[$swap], $ordered[$index]];

        DB::transaction(function () use ($ordered): void {
            foreach (array_values($ordered) as $position => $each) {
                $each->update(['position' => $position + 1]);
            }
        });

        $this->audit->record('hr_course_step_moved', $actor, 'hr_course', $step->hr_course_id, null, ['step_id' => $step->id, 'direction' => $direction]);
    }

    /**
     * @param  array<string, mixed>  $input  Validated by the controller: kind, prompt, options (one per line), correct.
     */
    public function addQuestion(HrCourse $course, array $input, User $actor): HrCourseQuestion
    {
        if ($input['kind'] === 'true_false') {
            $options = ['True', 'False'];
            $correct = [($input['truth'] ?? '') === 'false' ? 1 : 0];
        } else {
            $options = collect(preg_split('/\R/', (string) ($input['options'] ?? '')) ?: [])
                ->map(fn (string $line): string => trim($line))->filter(fn (string $line): bool => $line !== '')->values()->all();

            if (count($options) < 2) {
                throw new LeaveDenied('Write at least two answers, one per line.');
            }

            if (count($options) > 10) {
                throw new LeaveDenied('Write at most ten answers.');
            }

            $correct = collect(preg_split('/[\s,;]+/', (string) ($input['correct'] ?? '')) ?: [])
                ->filter(fn (string $number): bool => ctype_digit($number))
                ->map(fn (string $number): int => (int) $number - 1)->unique()->sort()->values()->all();

            if ($correct === [] || max($correct) >= count($options) || min($correct) < 0) {
                throw new LeaveDenied('Give the number of each right answer, counting the answers from 1.');
            }

            if ($input['kind'] === 'single' && count($correct) !== 1) {
                throw new LeaveDenied('A question with one right answer takes exactly one number.');
            }
        }

        $question = $course->questions()->create([
            'position' => (int) $course->questions()->max('position') + 1,
            'kind' => $input['kind'],
            'prompt' => trim((string) $input['prompt']),
            'options' => $options,
            'correct' => $correct,
        ]);

        $this->audit->record('hr_course_question_added', $actor, 'hr_course', $course->id, null, ['question_id' => $question->id, 'kind' => $question->kind]);

        return $question;
    }

    public function removeQuestion(HrCourseQuestion $question, User $actor): void
    {
        $this->audit->record('hr_course_question_removed', $actor, 'hr_course', $question->hr_course_id, ['question_id' => $question->id, 'prompt' => $question->prompt]);
        $question->delete();
    }

    /** @param  array{department: int|null, company: int|null, grade: int|null, country: string|null}  $facts */
    public function includes(HrCourse $course, array $facts): bool
    {
        return ($course->department_id === null || $course->department_id === $facts['department'])
            && ($course->company_id === null || $course->company_id === $facts['company'])
            && $course->coversGrade($facts['grade'])
            && ($course->country_code === null || strtoupper($course->country_code) === $facts['country']);
    }

    public function isFor(HrCourse $course, User $person): bool
    {
        return $this->includes($course, $this->audience->facts(collect([$person]))[$person->id]);
    }

    /**
     * Whether the person builds and keeps this course: group HR for a course for the whole group; HR covering its
     * company, or its whole country, for a course limited to one.
     */
    public function manages(User $user, HrCourse $course): bool
    {
        return $this->access->manages($user) && $this->audience->manages($user, $course);
    }

    /**
     * May open the course page and its material: the HR people who keep it; anyone else when the course is published
     * and either addressed to them or already given to them.
     */
    public function canOpen(User $user, HrCourse $course): bool
    {
        if ($this->manages($user, $course)) {
            return true;
        }

        return $course->isPublished()
            && ($this->isFor($course, $user) || HrCourseEnrolment::query()->where('hr_course_id', $course->id)->where('user_id', $user->id)->exists());
    }

    /** The document gate's question for a slide deck. */
    public function canOpenStep(User $user, HrCourseStep $step): bool
    {
        $course = HrCourse::query()->find($step->hr_course_id);

        return $course !== null && $this->canOpen($user, $course);
    }

    /**
     * The published optional courses addressed to this person that they have not started yet.
     *
     * @param  list<int>  $taken  Course ids the person already has.
     * @return Collection<int, HrCourse>
     */
    public function catalogue(User $person, array $taken): Collection
    {
        $facts = $this->audience->facts(collect([$person]))[$person->id];

        return HrCourse::query()->where('status', HrCourse::PUBLISHED)->whereNotIn('id', $taken)
            ->withCount('steps')->orderBy('title')->get()
            ->filter(fn (HrCourse $course): bool => $this->includes($course, $facts))->values();
    }

    /**
     * Everyone on staff a course is addressed to.
     *
     * @return Collection<int, User>
     */
    public function audienceOf(HrCourse $course): Collection
    {
        return $this->audienceQuery($course)->with('department:id,name')->orderBy('name')->get();
    }

    /**
     * Everyone on staff a course is addressed to, as a query matched in the database.
     *
     * @return Builder<User>
     */
    public function audienceQuery(HrCourse $course): Builder
    {
        return $this->audience->constrainToAudience(Departments::staff(User::query()), $course);
    }

    /** @return Collection<int, User> Everyone on staff, by name. */
    public function staff(): Collection
    {
        return $this->staff ??= Departments::staff(User::query())->with('department:id,name')->orderBy('name')->get();
    }

    /**
     * A course made by HR for part of the group must be for people inside that part: their company, or a country
     * they look after whole. Only group HR makes a course for everyone.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws LeaveDenied
     */
    private function assertAudience(array $input, User $actor): void
    {
        $country = ($input['country_code'] ?? '') === '' ? null : (string) $input['country_code'];
        $company = ($input['company_id'] ?? '') === '' ? null : (int) $input['company_id'];

        if (! $this->audience->managesAudience($actor, $country, $company)) {
            throw new LeaveDenied('Choose a company or country you look after as the audience: only HR for the whole group makes a course for everyone.');
        }
    }

    /**
     * What a course's audience is, in words.
     *
     * @param  array{companies: array<int, string>, grades: array<int, string>, countries: list<string>}  $choices
     */
    public function describeAudience(HrCourse $course, array $choices): string
    {
        $parts = array_filter([
            $course->department_id ? ($course->department?->name ?? 'A removed department') : null,
            $course->country_code,
            $course->company_id ? ($choices['companies'][$course->company_id] ?? 'Company #'.$course->company_id) : null,
            $course->gradesText($choices['grades']),
        ]);

        return $parts === [] ? 'everyone' : implode(' · ', $parts);
    }

    private function storeSlides(HrCourseStep $step, UploadedFile $pdf, User $actor): string
    {
        $path = (string) $pdf->getRealPath();

        if ($pdf->getSize() > self::MAX_SLIDE_BYTES) {
            throw new LeaveDenied('The PDF is larger than 20 MB.');
        }

        if ((new finfo(FILEINFO_MIME_TYPE))->file($path) !== 'application/pdf') {
            throw new LeaveDenied('Upload the slide deck as a PDF.');
        }

        $this->scanner->assertClean($path);

        // The store's own limit is lower than a slide deck needs; it is lifted for this one upload only.
        $limit = config('hr.documents.max_bytes');
        config(['hr.documents.max_bytes' => max((int) $limit, self::MAX_SLIDE_BYTES)]);

        try {
            $stored = $this->store->storeUpload($pdf, 'hr_course_material', $step, $actor);
        } finally {
            config(['hr.documents.max_bytes' => $limit]);
        }

        return $stored->id;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function details(array $input): array
    {
        $blank = fn (string $key): mixed => ($input[$key] ?? '') === '' ? null : $input[$key];

        return [
            'title' => trim((string) $input['title']),
            'summary' => $blank('summary'),
            'estimated_minutes' => $blank('estimated_minutes'),
            'mandatory' => (bool) ($input['mandatory'] ?? false),
            'day_one' => (bool) ($input['day_one'] ?? false),
            'any_order' => (bool) ($input['any_order'] ?? false),
            'department_id' => $blank('department_id'),
            'country_code' => $blank('country_code') === null ? null : strtoupper((string) $input['country_code']),
            'company_id' => $blank('company_id'),
            ...Audience::gradeLimit($input),
            'renew_months' => $blank('renew_months'),
            'pass_mark' => (int) ($input['pass_mark'] ?? 80),
            'max_attempts' => $blank('max_attempts'),
        ];
    }

    /** @return array<string, mixed> */
    private function facts(HrCourse $course): array
    {
        return $course->only(['title', 'status', 'mandatory', 'day_one', 'any_order', 'department_id', 'country_code', 'company_id', 'grade_ids', 'grades_excluded', 'renew_months', 'pass_mark', 'max_attempts']);
    }
}
