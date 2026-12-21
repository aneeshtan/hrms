<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Documents\DocumentStore;
use App\Hr\Learning\Courses;
use App\Hr\Learning\Progress;
use App\Hr\LeaveDenied;
use App\Models\Department;
use App\Models\Document;
use App\Models\EmployeeProfile;
use App\Models\HrCourse;
use App\Models\HrCourseAttempt;
use App\Models\HrCourseEnrolment;
use App\Models\HrCourseQuestion;
use App\Models\HrCourseStep;
use App\Models\HrGrade;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Learning: the course builder, taking a course and its quiz, certificates, assignment, reminders and reports. */
class LearningTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    public function test_hr_builds_and_publishes_a_mandatory_course_and_everyone_is_given_it(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.learning.index'))->assertOk()->assertSee('Courses (0)')->assertSee('Add a course');

        $this->actingAsStaff($this->hr)->post(route('hr.learning.courses.store'), $this->details(['title' => 'Anti-harassment', 'mandatory' => 1]))
            ->assertSessionHasNoErrors()->assertSessionHas('hr_status');
        $course = HrCourse::query()->sole();
        $this->assertSame(HrCourse::DRAFT, $course->status);
        $this->assertTrue($course->mandatory);

        // Nothing to publish yet.
        $this->actingAsStaff($this->hr)->put(route('hr.learning.courses.status', $course), ['status' => 'published'])
            ->assertSessionHas('hr_error', 'Add at least one step or question before publishing the course.');

        $this->actingAsStaff($this->hr)->post(route('hr.learning.steps.store', $course), ['kind' => 'text', 'title' => 'What it means', 'body' => 'Respect everyone.'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.steps.store', $course), ['kind' => 'slides', 'title' => 'The deck', 'pdf' => UploadedFile::fake()->createWithContent('deck.pdf', $this->pdfBytes())])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.steps.store', $course), ['kind' => 'video', 'title' => 'Watch', 'video_url' => 'https://videos.example.com/anti-harassment'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.steps.store', $course), ['kind' => 'video', 'title' => 'Bad', 'video_url' => 'javascript:alert(1)'])->assertSessionHasErrors('video_url');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.steps.store', $course), ['kind' => 'slides', 'title' => 'Not a PDF', 'pdf' => UploadedFile::fake()->createWithContent('deck.pdf', 'only text')])
            ->assertSessionHas('hr_error', 'The step was not added: Upload the slide deck as a PDF.');

        $steps = $course->steps()->get();
        $this->assertSame(['text', 'slides', 'video'], $steps->pluck('kind')->all());
        $document = Document::query()->sole();
        $this->assertSame('hr_course_material', $document->category);
        $this->assertTrue($document->documentable->is($steps[1]));

        $this->actingAsStaff($this->hr)->post(route('hr.learning.questions.store', $course), ['kind' => 'single', 'prompt' => 'Who deserves respect?', 'options' => "Only managers\nEveryone\nNobody", 'correct' => '2'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.questions.store', $course), ['kind' => 'single', 'prompt' => 'Bad', 'options' => "A\nB", 'correct' => '1, 2'])
            ->assertSessionHas('hr_error', 'The question was not added: A question with one right answer takes exactly one number.');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.questions.store', $course), ['kind' => 'multiple', 'prompt' => 'Bad', 'options' => "A\nB", 'correct' => '3'])
            ->assertSessionHas('hr_error', 'The question was not added: Give the number of each right answer, counting the answers from 1.');
        $this->actingAsStaff($this->hr)->post(route('hr.learning.questions.store', $course), ['kind' => 'true_false', 'prompt' => 'Jokes about someone are fine.', 'truth' => 'false'])->assertSessionHas('hr_status');
        $this->assertSame([1], HrCourseQuestion::query()->where('kind', 'true_false')->sole()->correct);

        $this->actingAsStaff($this->hr)->get(route('hr.learning.courses.edit', $course))->assertOk()->assertSee('Steps (3)')->assertSee('Quiz (2 questions)')->assertSee('Video files cannot be uploaded here');

        $this->actingAsStaff($this->hr)->put(route('hr.learning.courses.status', $course), ['status' => 'published'])
            ->assertSessionHas('hr_status', 'Anti-harassment is published. It was given to 3 people, who are told in the bell.');

        $enrolment = HrCourseEnrolment::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame('mandatory', $enrolment->source);
        $this->assertSame('2027-03-04', $enrolment->due_on->toDateString());
        $bell = $this->person->unreadNotifications()->sole();
        $this->assertSame(HrNotice::COURSE_ASSIGNED, $bell->data['kind']);
        $this->assertSame('New course for you: Anti-harassment', $bell->data['title']);

        $this->actingAsStaff($this->person)->get(route('hr.learning.index'))->assertOk()
            ->assertSee('My courses (1 to do)')->assertSee('Anti-harassment')->assertSee('4 Mar 2027')->assertDontSee('Check a certificate');
        $this->actingAsStaff($this->hr)->get(route('hr.learning.index'))->assertOk()
            ->assertSee('Completion by course')->assertSee('Quiz pass rates')->assertSee('Check a certificate');
    }

    public function test_staff_cannot_build_courses_or_see_drafts(): void
    {
        $draft = HrCourse::factory()->draft()->create(['title' => 'Secret draft']);
        $step = HrCourseStep::factory()->create(['hr_course_id' => $draft->id]);
        $question = HrCourseQuestion::factory()->create(['hr_course_id' => $draft->id]);

        $this->actingAsStaff($this->person)->post(route('hr.learning.courses.store'), $this->details())->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.learning.courses.edit', $draft))->assertForbidden();
        $this->actingAsStaff($this->person)->put(route('hr.learning.courses.update', $draft), $this->details())->assertForbidden();
        $this->actingAsStaff($this->person)->put(route('hr.learning.courses.status', $draft), ['status' => 'published'])->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.learning.steps.store', $draft), ['kind' => 'text', 'title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->actingAsStaff($this->person)->delete(route('hr.learning.steps.destroy', $step))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.learning.questions.store', $draft), ['kind' => 'true_false', 'prompt' => 'x'])->assertForbidden();
        $this->actingAsStaff($this->person)->delete(route('hr.learning.questions.destroy', $question))->assertForbidden();
        $this->assertSame(HrCourse::DRAFT, $draft->fresh()->status);

        $this->actingAsStaff($this->person)->get(route('hr.learning.courses.show', $draft))->assertNotFound();
        $this->actingAsStaff($this->person)->post(route('hr.learning.courses.enrol', $draft))->assertSessionHas('hr_error', 'This course is not open to you.');
        $this->actingAsStaff($this->person)->get(route('hr.learning.index'))->assertOk()->assertDontSee('Secret draft')->assertSee('No optional course is open to you');
        $this->actingAsStaff($this->hr)->get(route('hr.learning.courses.show', $draft))->assertOk()->assertSee('Secret draft');
    }

    public function test_a_course_reaches_only_its_audience(): void
    {
        $sales = Department::factory()->create(['name' => 'Sales']);
        $operations = Department::factory()->create(['name' => 'Operations']);
        $this->person->forceFill(['department_id' => $sales->id])->save();
        $this->other->forceFill(['department_id' => $operations->id])->save();

        $course = HrCourse::factory()->create(['title' => 'Selling well', 'department_id' => $sales->id]);
        $step = HrCourseStep::factory()->create(['hr_course_id' => $course->id, 'kind' => 'slides', 'body' => null]);
        $document = app(DocumentStore::class)->storeContents($this->pdfBytes(), 'hr_course_material', 'deck.pdf', $step, $this->hr);
        $step->update(['document_id' => $document->id]);

        $this->actingAsStaff($this->person)->get(route('hr.learning.index'))->assertSee('Catalogue (1)')->assertSee('Selling well');
        $this->actingAsStaff($this->other)->get(route('hr.learning.index'))->assertSee('Catalogue (0)')->assertDontSee('Selling well');
        $this->actingAsStaff($this->other)->get(route('hr.learning.courses.show', $course))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.learning.courses.enrol', $course))->assertSessionHas('hr_error', 'This course is not open to you.');
        $this->actingAsStaff($this->other)->get(route('documents.view', $document))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('hr.learning.steps.open', $step))->assertForbidden();

        // The slides open only once the person has started the course.
        $this->actingAsStaff($this->person)->get(route('hr.learning.steps.open', $step))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.learning.courses.enrol', $course))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->person)->get(route('hr.learning.steps.open', $step))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // A mandatory course limited to a department is given only there.
        $mandatory = HrCourse::factory()->mandatory()->create(['department_id' => $operations->id]);
        $this->artisan('hr:learning')->assertSuccessful();
        $this->assertSame([$this->other->id], HrCourseEnrolment::query()->where('hr_course_id', $mandatory->id)->pluck('user_id')->all());
    }

    public function test_a_course_is_for_several_grades_or_for_everyone_except_some(): void
    {
        [$junior, $senior, $director] = array_map(fn (string $name): int => HrGrade::factory()->create(['code' => substr($name, 0, 3), 'name' => $name])->id, ['Junior', 'Senior', 'Director']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'grade_id' => $junior]);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'grade_id' => $senior]);
        $add = fn (array $data) => $this->actingAsStaff($this->hr)->post(route('hr.learning.courses.store'), $this->details($data));

        $add(['title' => 'First steps', 'grade_mode' => 'only', 'grade_ids' => [$junior, $director]])->assertSessionHasNoErrors();
        $add(['title' => 'Phone manners', 'grade_mode' => 'except', 'grade_ids' => [$junior, $director]])->assertSessionHasNoErrors();
        $add(['title' => 'No grade ticked', 'grade_mode' => 'only'])->assertSessionHasErrors('grade_ids');

        $only = HrCourse::query()->where('title', 'First steps')->sole();
        $except = HrCourse::query()->where('title', 'Phone manners')->sole();
        $names = fn (HrCourse $course): array => app(Courses::class)->audienceOf($course)->pluck('name')->all();
        $this->assertContains('Sami Staff', $names($only));
        $this->assertNotContains('Omar Other', $names($only));
        $this->assertNotContains('Hana HR', $names($only));
        $this->assertNotContains('Sami Staff', $names($except));
        $this->assertContains('Omar Other', $names($except));
        $this->assertContains('Hana HR', $names($except));

        $this->get(route('hr.learning.courses.edit', $except))->assertOk()->assertSee('For every grade except Junior and Director')->assertSee('Every grade except some');
        $this->get(route('hr.learning.index'))->assertOk()->assertSee('Junior and Director')->assertSee('Every grade except Junior and Director');
        $this->put(route('hr.learning.courses.update', $except), $this->details(['title' => 'Phone manners', 'grade_mode' => 'all']))->assertSessionHasNoErrors();
        $this->assertTrue($except->fresh()->forEveryone());
    }

    public function test_steps_in_order_then_a_quiz_graded_on_the_server_with_the_answers_kept_out_of_the_page(): void
    {
        $course = HrCourse::factory()->create(['title' => 'Safety first', 'pass_mark' => 100]);
        $first = HrCourseStep::factory()->create(['hr_course_id' => $course->id, 'position' => 1, 'title' => 'Read this', 'body' => 'Wear a helmet.']);
        $second = HrCourseStep::factory()->create(['hr_course_id' => $course->id, 'position' => 2, 'title' => 'Then this', 'body' => 'Hidden until the first is done.']);
        $single = HrCourseQuestion::factory()->create(['hr_course_id' => $course->id, 'prompt' => 'Wear what?', 'options' => ['A hat', 'A helmet', 'Nothing'], 'correct' => [1]]);
        $multiple = HrCourseQuestion::factory()->create(['hr_course_id' => $course->id, 'kind' => 'multiple', 'prompt' => 'Which are safe?', 'options' => ['Gloves', 'Sandals', 'Goggles'], 'correct' => [0, 2]]);

        $this->actingAsStaff($this->person)->post(route('hr.learning.courses.enrol', $course));
        $enrolment = HrCourseEnrolment::query()->sole();
        $this->assertSame('self', $enrolment->source);

        $this->actingAsStaff($this->person)->get(route('hr.learning.courses.show', $course))->assertOk()
            ->assertSee('Wear a helmet.')->assertDontSee('Hidden until the first is done.')->assertSee('Locked');
        $this->actingAsStaff($this->person)->post(route('hr.learning.steps.done', $second))->assertSessionHas('hr_error', 'Finish the steps before this one first.');
        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course))->assertSessionHas('hr_error', 'Finish every step before taking the quiz.');

        $this->actingAsStaff($this->person)->post(route('hr.learning.steps.done', $first))->assertSessionHas('hr_status', 'Marked as done.');
        $this->actingAsStaff($this->person)->post(route('hr.learning.steps.done', $second))->assertSessionHas('hr_status');
        $this->assertNull($enrolment->fresh()->completed_at);

        // Someone else cannot mark steps or open the person's attempt.
        $this->actingAsStaff($this->other)->post(route('hr.learning.steps.done', $first))->assertSessionHas('hr_error', 'This course is not given to you.');

        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course))->assertRedirect();
        $attempt = HrCourseAttempt::query()->sole();
        $this->assertEqualsCanonicalizing([$single->id, $multiple->id], $attempt->question_order);
        $this->actingAsStaff($this->other)->get(route('hr.learning.attempts.show', $attempt))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.learning.attempts.submit', $attempt), ['answers' => []])->assertForbidden();

        $page = $this->actingAsStaff($this->person)->get(route('hr.learning.attempts.show', $attempt))->assertOk()
            ->assertSee('Wear what?')->assertSee('A helmet')->assertSee('Choose all that apply');
        // The quiz form holds each question's choices by position and nothing that marks the right ones.
        $this->assertSame(1, preg_match('#<form method="POST" action="'.preg_quote(route('hr.learning.attempts.submit', $attempt), '#').'".*?</form>#s', $page->getContent(), $form));
        $html = $form[0];
        $this->assertStringNotContainsString('correct', strtolower($html));
        $this->assertStringNotContainsString('right', strtolower($html));
        $this->assertStringNotContainsString('checked', $html);
        $this->assertSame(6, substr_count($html, 'name="answers['));
        $this->assertSame(1, substr_count($html, 'name="answers['.$single->id.']" value="1"'));

        // The certificate does not exist before passing.
        $this->actingAsStaff($this->person)->get(route('hr.learning.certificate', $enrolment))->assertForbidden();

        // Half right: the multiple-choice answer misses one of the two.
        $this->actingAsStaff($this->person)->post(route('hr.learning.attempts.submit', $attempt), ['answers' => [$single->id => '1', $multiple->id => ['0']]])
            ->assertSessionHas('hr_error', 'You scored 50%. The pass mark is 100%.');
        $attempt->refresh();
        $this->assertSame(50, $attempt->score_percent);
        $this->assertFalse($attempt->passed);
        $this->assertNull($enrolment->fresh()->completed_at);
        $this->actingAsStaff($this->person)->post(route('hr.learning.attempts.submit', $attempt), ['answers' => []])->assertSessionHas('hr_error', 'This attempt was already handed in.');

        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course));
        $second = HrCourseAttempt::query()->latest('id')->first();
        $this->assertNotSame($attempt->id, $second->id);
        // Picking every option of the multiple-choice question is not right either: only the exact set counts.
        $this->actingAsStaff($this->person)->post(route('hr.learning.attempts.submit', $second), ['answers' => [$single->id => '1', $multiple->id => ['0', '1', '2']]])
            ->assertSessionHas('hr_error', 'You scored 50%. The pass mark is 100%.');

        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course));
        $third = HrCourseAttempt::query()->latest('id')->first();
        $this->actingAsStaff($this->person)->post(route('hr.learning.attempts.submit', $third), ['answers' => [$single->id => '1', $multiple->id => ['2', '0']]])
            ->assertSessionHas('hr_status', 'You passed with 100%. You have completed Safety first and your certificate is ready.');

        $enrolment->refresh();
        $this->assertNotNull($enrolment->completed_at);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{12}$/', $enrolment->certificate_code);
        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course))->assertSessionHas('hr_error', 'You have already completed this course.');

        $this->actingAsStaff($this->person)->get(route('hr.learning.certificate', $enrolment))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAsStaff($this->other)->get(route('hr.learning.certificate', $enrolment))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.learning.certificate', $enrolment))->assertOk();

        $this->actingAsStaff($this->person)->get(route('hr.learning.index'))->assertSee('Done and certificates (1)')->assertSee($enrolment->certificate_code);
        $this->actingAsStaff($this->hr)->get(route('hr.learning.index', ['check' => strtolower($enrolment->certificate_code)]))->assertOk()
            ->assertSee('Genuine')->assertSee('Sami Staff completed Safety first');
        $this->actingAsStaff($this->hr)->get(route('hr.learning.index', ['check' => 'NOPE12345678']))->assertSee('Not found');
        // Staff cannot check certificates.
        $this->actingAsStaff($this->other)->get(route('hr.learning.index', ['check' => $enrolment->certificate_code]))->assertOk()->assertDontSee('Genuine');

        // HR's pass rates: three attempts, one passed.
        $this->actingAsStaff($this->hr)->get(route('hr.learning.index'))->assertSeeInOrder(['Quiz pass rates', 'Safety first', '3', '1', '33%', '67%', '1']);
    }

    public function test_attempts_are_limited_when_hr_says_so(): void
    {
        $course = HrCourse::factory()->create(['max_attempts' => 1, 'pass_mark' => 50]);
        $question = HrCourseQuestion::factory()->create(['hr_course_id' => $course->id]);
        $this->actingAsStaff($this->person)->post(route('hr.learning.courses.enrol', $course));

        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course));
        $attempt = HrCourseAttempt::query()->sole();
        $this->actingAsStaff($this->person)->post(route('hr.learning.attempts.submit', $attempt), ['answers' => [$question->id => '0']])->assertSessionHas('hr_error');

        $this->actingAsStaff($this->person)->post(route('hr.learning.quiz.start', $course))
            ->assertSessionHas('hr_error', 'You have used every attempt this course allows. Ask HR for help.');
        $this->assertSame(1, HrCourseAttempt::query()->count());
        $this->actingAsStaff($this->person)->get(route('hr.learning.courses.show', $course))->assertOk()->assertSee('No attempts left');
    }

    /**
     * The sequential guarantees behind the row locks: a repeated start returns the open attempt, the limit holds, and a
     * second submit of the same attempt (even from a copy loaded before the first) keeps the first score. A true
     * parallel race needs two connections, which the SQLite test database cannot give.
     */
    public function test_a_repeated_start_reuses_the_open_attempt_and_a_second_submit_keeps_the_first_score(): void
    {
        $course = HrCourse::factory()->create(['max_attempts' => 1, 'pass_mark' => 100]);
        $question = HrCourseQuestion::factory()->create(['hr_course_id' => $course->id]);
        $progress = app(Progress::class);
        $enrolment = $progress->enrol($course, $this->person);

        $first = $progress->startAttempt($enrolment, $this->person);
        $again = $progress->startAttempt($enrolment->fresh(), $this->person);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, HrCourseAttempt::query()->count());

        $wrong = collect(range(0, count($question->options) - 1))->first(fn (int $option): bool => ! in_array($option, (array) $question->correct, false));
        $stale = HrCourseAttempt::query()->findOrFail($first->id);
        $progress->submit($first, [$question->id => (string) $wrong], $this->person);
        $this->assertSame(0, $first->fresh()->score_percent);

        try {
            $progress->submit($stale, [$question->id => (string) $question->correct[0]], $this->person);
            $this->fail('A second submit of the same attempt was accepted.');
        } catch (LeaveDenied $denied) {
            $this->assertSame('This attempt was already handed in.', $denied->getMessage());
        }

        $this->assertSame(0, $first->fresh()->score_percent);
        $this->assertFalse($first->fresh()->passed);

        $this->expectException(LeaveDenied::class);
        $this->expectExceptionMessage('You have used every attempt this course allows. Ask HR for help.');
        try {
            $progress->startAttempt($enrolment->fresh(), $this->person);
        } finally {
            $this->assertSame(1, HrCourseAttempt::query()->count());
        }
    }

    public function test_a_course_without_a_quiz_is_complete_when_every_step_is_done(): void
    {
        $course = HrCourse::factory()->create(['any_order' => true]);
        $first = HrCourseStep::factory()->create(['hr_course_id' => $course->id, 'position' => 1]);
        $second = HrCourseStep::factory()->create(['hr_course_id' => $course->id, 'position' => 2]);
        $this->actingAsStaff($this->person)->post(route('hr.learning.courses.enrol', $course));

        // Any order: the second step first.
        $this->actingAsStaff($this->person)->post(route('hr.learning.steps.done', $second))->assertSessionHas('hr_status', 'Marked as done.');
        $this->actingAsStaff($this->person)->post(route('hr.learning.steps.done', $first))->assertSessionHas('hr_status');
        $this->assertNotNull(HrCourseEnrolment::query()->sole()->certificate_code);
    }

    public function test_a_new_joiner_is_given_the_first_week_course_due_a_week_after_joining(): void
    {
        $course = HrCourse::factory()->dayOne()->create(['title' => 'Welcome to Westwind']);
        HrCourseStep::factory()->create(['hr_course_id' => $course->id]);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'joined_on' => '2027-01-30']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'joined_on' => '2025-01-01']);

        $this->artisan('hr:learning')->expectsOutputToContain('1 course assignment made')->assertSuccessful();

        $enrolment = HrCourseEnrolment::query()->sole();
        $this->assertSame($this->person->id, $enrolment->user_id);
        $this->assertSame('day_one', $enrolment->source);
        $this->assertSame('2027-02-06', $enrolment->due_on->toDateString());
        $this->assertSame(HrNotice::COURSE_ASSIGNED, $this->person->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(0, $this->other->unreadNotifications()->count());

        // Running again gives nothing twice.
        $this->artisan('hr:learning')->expectsOutputToContain('0 course assignments made')->assertSuccessful();

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Start the course Welcome to Westwind')->assertSee('Part of your first week.')->assertSee('Due 6 Feb 2027');
        $this->actingAsStaff($this->other)->get(route('hr.index'))->assertOk()->assertDontSee('Part of your first week.');
        // For someone who joined long ago the course is optional, in the catalogue.
        $this->actingAsStaff($this->other)->get(route('hr.learning.index'))->assertSee('Catalogue (1)');
    }

    public function test_a_completion_older_than_the_renewal_period_is_given_again(): void
    {
        $course = HrCourse::factory()->mandatory()->create(['renew_months' => 12]);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->person->id, 'assigned_on' => '2025-12-01', 'due_on' => '2025-12-31', 'completed_at' => '2026-01-10 08:00:00', 'certificate_code' => 'OLDCODE00001']);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->other->id, 'assigned_on' => '2026-05-01', 'due_on' => '2026-05-31', 'completed_at' => '2026-05-10 08:00:00', 'certificate_code' => 'OLDCODE00002']);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->hr->id, 'assigned_on' => '2026-05-01', 'due_on' => '2026-05-31', 'completed_at' => '2026-05-10 08:00:00', 'certificate_code' => 'OLDCODE00003']);

        $this->artisan('hr:learning')->assertSuccessful();

        $renewal = HrCourseEnrolment::query()->where('source', 'renewal')->sole();
        $this->assertSame($this->person->id, $renewal->user_id);
        $this->assertSame('2027-03-04', $renewal->due_on->toDateString());
        $this->assertSame('Time to renew: '.$course->title, $this->person->unreadNotifications()->sole()->data['title']);
        $this->assertSame(2, HrCourseEnrolment::query()->where('user_id', $this->person->id)->count());
        $this->assertSame(1, HrCourseEnrolment::query()->where('user_id', $this->other->id)->count());
    }

    public function test_an_overdue_course_is_reminded_at_most_once_every_seven_days(): void
    {
        $course = HrCourse::factory()->mandatory()->create(['title' => 'Fire safety']);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->person->id, 'assigned_on' => '2026-12-01', 'due_on' => '2026-12-31', 'last_reminded_on' => '2026-12-01']);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->other->id, 'assigned_on' => '2027-01-20', 'due_on' => '2027-02-19', 'last_reminded_on' => '2027-01-20']);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->hr->id, 'assigned_on' => '2026-12-01', 'due_on' => '2026-12-31', 'completed_at' => '2026-12-20 08:00:00', 'certificate_code' => 'DONE00000001']);

        $this->artisan('hr:learning')->expectsOutputToContain('1 overdue reminder sent')->assertSuccessful();
        $bell = $this->person->unreadNotifications()->sole();
        $this->assertSame(HrNotice::COURSE_OVERDUE, $bell->data['kind']);
        $this->assertSame('Fire safety is overdue', $bell->data['title']);
        $this->assertSame(0, $this->other->unreadNotifications()->count());
        $this->assertSame(0, $this->hr->unreadNotifications()->count());

        $this->travelTo(CarbonImmutable::parse('2027-02-08 06:00:00', 'UTC'));
        $this->artisan('hr:learning')->expectsOutputToContain('0 overdue reminders sent')->assertSuccessful();
        $this->assertSame(1, $this->person->notifications()->count());

        $this->travelTo(CarbonImmutable::parse('2027-02-09 06:00:00', 'UTC'));
        $this->artisan('hr:learning')->expectsOutputToContain('1 overdue reminder sent')->assertSuccessful();
        $this->assertSame(2, $this->person->notifications()->count());

        // HR sees the overdue list.
        $this->actingAsStaff($this->hr)->get(route('hr.learning.index'))->assertSee('Overdue (1)')->assertSeeInOrder(['Overdue (1)', 'Sami Staff', 'Fire safety', '31 Dec 2026', '40']);
    }

    public function test_a_manager_sees_only_their_direct_reports_completion_and_never_scores(): void
    {
        $manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person->forceFill(['reports_to_id' => $manager->id])->save();
        $course = HrCourse::factory()->create(['title' => 'Team course', 'pass_mark' => 50]);
        $other = HrCourse::factory()->mandatory()->create(['title' => 'Elsewhere course']);
        $enrolment = HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $this->person->id, 'completed_at' => now(), 'certificate_code' => 'TEAMCODE0001']);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $other->id, 'user_id' => $this->other->id]);
        HrCourseAttempt::query()->create(['hr_course_enrolment_id' => $enrolment->id, 'hr_course_id' => $course->id, 'user_id' => $this->person->id, 'question_order' => [], 'answers' => [], 'score_percent' => 77, 'passed' => true, 'submitted_at' => now()]);

        $this->actingAsStaff($manager)->get(route('hr.learning.index'))->assertOk()
            ->assertSee('My team and their courses')->assertSeeInOrder(['Sami Staff', 'Team course', 'Done'])
            ->assertDontSee('Omar Other')->assertDontSee('Elsewhere course')->assertDontSee('77%')->assertDontSee('TEAMCODE0001');
        $this->actingAsStaff($manager)->get(route('hr.learning.certificate', $enrolment))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('hr.learning.index'))->assertOk()->assertDontSee('My team and their courses')->assertDontSee('Sami Staff');
    }

    /** @return array<string, mixed> */
    private function details(array $overrides = []): array
    {
        return $overrides + ['title' => 'Course', 'summary' => 'About it', 'estimated_minutes' => 15, 'pass_mark' => 80, 'mandatory' => 0, 'day_one' => 0, 'any_order' => 0];
    }

    private function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }
}
