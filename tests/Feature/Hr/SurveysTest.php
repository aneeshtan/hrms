<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Engage\Surveys;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrSuggestion;
use App\Models\HrSurvey;
use App\Models\HrSurveyInvitation;
use App\Models\HrSurveyQuestion;
use App\Models\HrSurveyResponse;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Staff surveys: defining, sending by hand and by the daily command, answering once, results, and the suggestion box. */
class SurveysTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    public function test_the_page_renders_for_staff_and_for_hr(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.surveys.index'))->assertOk()
            ->assertSee('Waiting for you (0)')
            ->assertSee('Suggestion box')
            ->assertSee('You said, we did')
            ->assertDontSee('All surveys')
            ->assertDontSee('Suggestions received');

        $this->actingAsStaff($this->hr)->get(route('hr.surveys.index'))->assertOk()
            ->assertSee('All surveys (0)')
            ->assertSee('Add the built-in surveys')
            ->assertSee('Exit themes, last 12 months')
            ->assertSee('Suggestions received (0)');
    }

    public function test_hr_adds_the_built_in_surveys_once_and_staff_cannot(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.surveys.defaults'))->assertForbidden();
        $this->assertSame(0, HrSurvey::query()->count());

        $this->actingAsStaff($this->hr)->post(route('hr.surveys.defaults'))->assertSessionHas('hr_status');

        $this->assertSame(
            [['onboarding_joiner', 30], ['onboarding_joiner', 90], ['onboarding_buddy', 30], ['onboarding_manager', 90], ['exit', null]],
            HrSurvey::query()->orderBy('id')->get()->map(fn (HrSurvey $survey): array => [$survey->kind, $survey->send_day])->all(),
        );
        $reason = HrSurvey::query()->where('kind', 'exit')->sole()->questions->first();
        $this->assertSame(HrSurveyQuestion::CHOICE, $reason->type);
        $this->assertSame(Surveys::EXIT_REASONS, $reason->options);

        $this->actingAsStaff($this->hr)->post(route('hr.surveys.defaults'))->assertSessionHas('hr_error');
        $this->assertSame(5, HrSurvey::query()->count());

        $this->actingAsStaff($this->hr)->get(route('hr.surveys.index'))->assertOk()->assertSee('Your first 30 days')->assertSee('New joiner, day 30');
    }

    public function test_hr_defines_a_survey_with_questions_and_staff_cannot(): void
    {
        $data = [
            'title' => 'Office move', 'kind' => 'pulse', 'is_anonymous' => '1', 'send_day' => '30',
            'questions' => [
                ['label' => 'How do you feel about the move?', 'type' => 'rating', 'is_required' => '1'],
                ['label' => '', 'type' => 'rating'],
                ['label' => 'Where do you prefer to work?', 'type' => 'choice', 'options' => 'Office, Home , Both', 'is_required' => '1'],
                ['label' => 'Anything else?', 'type' => 'text'],
            ],
        ];

        $this->actingAsStaff($this->person)->post(route('hr.surveys.store'), $data)->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.surveys.store'), $data)->assertSessionHas('hr_status');

        $survey = HrSurvey::query()->sole();
        $this->assertTrue($survey->is_anonymous);
        $this->assertNull($survey->send_day);
        $this->assertSame(['rating', 'choice', 'text'], $survey->questions->pluck('type')->all());
        $this->assertSame(['Office', 'Home', 'Both'], $survey->questions[1]->options);
        $this->assertFalse($survey->questions[2]->is_required);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_survey_created')->exists());

        // A choice question needs choices, and a survey needs a question.
        $data['questions'][2]['options'] = 'Only one';
        $this->actingAsStaff($this->hr)->post(route('hr.surveys.store'), $data)->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.surveys.store'), ['title' => 'Empty', 'kind' => 'pulse', 'questions' => [['label' => '']]])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.surveys.store'), ['title' => 'Bad', 'kind' => 'suggestion_box', 'questions' => [['label' => 'x']]])->assertSessionHasErrors('kind');
        $this->assertSame(1, HrSurvey::query()->count());
    }

    public function test_hr_sends_a_survey_to_everyone_a_department_or_chosen_people_once(): void
    {
        $survey = $this->survey();
        $department = Department::factory()->create();
        $this->other->forceFill(['department_id' => $department->id])->save();
        $send = fn (User $user, array $data) => $this->actingAsStaff($user)->post(route('hr.surveys.send', $survey), $data + ['closes_on' => '2027-03-24']);

        $send($this->person, ['audience' => 'all'])->assertForbidden();
        $send($this->hr, ['audience' => 'people'])->assertSessionHasErrors('people');
        $send($this->hr, ['audience' => 'all', 'closes_on' => '2027-03-01'])->assertSessionHas('hr_error', 'The closing date cannot be in the past.');
        $this->assertSame(0, HrSurveyInvitation::query()->count());

        $send($this->hr, ['audience' => 'department', 'department_id' => $department->id])->assertSessionHas('hr_status');
        $this->assertSame([$this->other->id], HrSurveyInvitation::query()->pluck('user_id')->all());
        $bell = $this->other->unreadNotifications()->sole();
        $this->assertSame(HrNotice::SURVEY_WAITING, $bell->data['kind']);
        $this->assertSame(route('hr.surveys.index').'#waiting', $bell->data['url']);

        $send($this->hr, ['audience' => 'people', 'people' => [$this->person->id, $this->other->id]]);
        $send($this->hr, ['audience' => 'all']);

        // Each person holds it once, however often it was sent that day.
        $this->assertSame(3, HrSurveyInvitation::query()->count());
        $this->assertSame(1, $this->other->notifications()->count());
        $this->assertSame('2027-03-24', HrSurveyInvitation::query()->where('user_id', $this->person->id)->sole()->closes_on->toDateString());
    }

    public function test_a_person_answers_once_and_only_their_own_invitation(): void
    {
        $survey = $this->survey();
        $invitation = $this->invite($survey, $this->person);
        [$rating, $text] = $survey->questions->all();

        $this->actingAsStaff($this->person)->get(route('hr.surveys.index'))->assertOk()->assertSee('Waiting for you (1)')->assertSee('HR sees your name');
        $this->actingAsStaff($this->person)->get(route('hr.surveys.answer', $invitation))->assertOk()->assertSee($rating->label)->assertSee('HR can read your answers together with your name.');

        // Nobody else opens or answers it.
        $this->actingAsStaff($this->other)->get(route('hr.surveys.answer', $invitation))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.surveys.submit', $invitation), ['answers' => [$rating->id => '4']])->assertForbidden();

        $submit = fn (array $answers) => $this->actingAsStaff($this->person)->post(route('hr.surveys.submit', $invitation), ['answers' => $answers]);

        $submit([$text->id => 'No rating given'])->assertRedirect(route('hr.surveys.answer', $invitation))->assertSessionHas('hr_error', 'Please answer: '.$rating->label);
        $submit([$rating->id => '9'])->assertSessionHas('hr_error');
        $this->assertSame(0, HrSurveyResponse::query()->count());

        $submit([$rating->id => '4', $text->id => 'More plants please'])->assertSessionHas('hr_status', 'Thank you. Your answers are saved.');

        $response = HrSurveyResponse::query()->with('answers')->sole();
        $this->assertSame($invitation->id, $response->invitation_id);
        $this->assertSame('2027-03-10', $response->responded_on->toDateString());
        $this->assertSame('4', $response->answers->firstWhere('question_id', $rating->id)->value);
        $this->assertSame('More plants please', $response->answers->firstWhere('question_id', $text->id)->body);
        $this->assertStringNotContainsString('plants', (string) DB::table('hr_survey_answers')->where('question_id', $text->id)->value('body'));

        // A second go changes nothing.
        $submit([$rating->id => '1'])->assertSessionHas('hr_error', 'You have already answered this survey. Answers cannot be changed.');
        $this->actingAsStaff($this->person)->get(route('hr.surveys.answer', $invitation))->assertRedirect();
        $this->assertSame(1, HrSurveyResponse::query()->count());
        $this->assertSame('4', DB::table('hr_survey_answers')->where('question_id', $rating->id)->value('value'));
        $this->actingAsStaff($this->person)->get(route('hr.surveys.index'))->assertSee('Waiting for you (0)');
    }

    public function test_a_closed_survey_cannot_be_answered(): void
    {
        $survey = $this->survey();
        $invitation = $this->invite($survey, $this->person, ['closes_on' => '2027-03-09']);

        $this->actingAsStaff($this->person)->post(route('hr.surveys.submit', $invitation), ['answers' => [$survey->questions[0]->id => '3']])
            ->assertSessionHas('hr_error', 'This survey has closed.');
        $this->assertSame(0, HrSurveyResponse::query()->count());
    }

    public function test_anonymous_responses_carry_no_link_to_the_person_and_stay_hidden_under_five(): void
    {
        $this->assertFalse(Schema::hasColumn('hr_survey_responses', 'user_id'));
        $this->assertFalse(Schema::hasColumn('hr_survey_answers', 'user_id'));
        $this->assertSame([], array_intersect(['created_at', 'updated_at'], Schema::getColumnListing('hr_survey_responses')));
        $this->assertSame([], array_intersect(['created_at', 'updated_at', 'answered_at'], Schema::getColumnListing('hr_survey_invitations')));

        $survey = $this->survey(anonymous: true);
        [$rating, $text] = $survey->questions->all();
        $people = User::factory()->count(5)->create();

        foreach ($people as $index => $member) {
            $invitation = $this->invite($survey, $member);

            if ($index === 4) {
                // Four answers so far: HR sees the rate and nothing else.
                $this->actingAsStaff($this->hr)->get(route('hr.surveys.results', $survey))->assertOk()
                    ->assertSee('Results are hidden for now')
                    ->assertSee('4 of 5 people')
                    ->assertDontSee('Secret note');
            }

            $this->actingAsStaff($member)->post(route('hr.surveys.submit', $invitation), ['answers' => [$rating->id => (string) ($index + 1), $text->id => 'Secret note '.$index]])
                ->assertSessionHas('hr_status', 'Thank you. Your answers are saved without your name.');
        }

        $this->assertSame(5, HrSurveyInvitation::query()->where('answered', true)->count());
        $this->assertSame(5, HrSurveyResponse::query()->whereNull('invitation_id')->count());
        $this->assertFalse(AuditLog::query()->where('action', 'hr_survey_answered')->exists());

        $this->actingAsStaff($this->hr)->get(route('hr.surveys.results', $survey))->assertOk()
            ->assertDontSee('Results are hidden for now')
            ->assertSee('100%')
            ->assertSee('3.0 of 5')
            ->assertSee('Secret note 2')
            ->assertDontSee('Who answered');

        // Nobody's answers can be opened one by one.
        $this->actingAsStaff($this->hr)->get(route('hr.surveys.response', [$survey, HrSurveyResponse::query()->first()]))->assertNotFound();
    }

    public function test_hr_reads_results_and_opens_one_persons_answers_with_an_audit_entry(): void
    {
        $survey = $this->survey();
        [$rating, $text] = $survey->questions->all();
        $this->invite($survey, $this->other);
        $invitation = $this->invite($survey, $this->person);
        $this->actingAsStaff($this->person)->post(route('hr.surveys.submit', $invitation), ['answers' => [$rating->id => '5', $text->id => 'Great team']]);
        $response = HrSurveyResponse::query()->sole();

        $this->actingAsStaff($this->person)->get(route('hr.surveys.results', $survey))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.surveys.response', [$survey, $response]))->assertForbidden();

        $this->actingAsStaff($this->hr)->get(route('hr.surveys.results', $survey))->assertOk()
            ->assertSee('50%')
            ->assertSee('1 of 2 people')
            ->assertSee('5.0 of 5')
            ->assertSee('1: 0 · 2: 0 · 3: 0 · 4: 0 · 5: 1')
            ->assertSee('Great team')
            ->assertSee('Who answered (1)')
            ->assertSee('Sami Staff');

        $this->assertFalse(AuditLog::query()->where('action', 'hr_survey_response_viewed')->exists());
        $this->actingAsStaff($this->hr)->get(route('hr.surveys.response', [$survey, $response]))->assertOk()->assertSee('Sami Staff')->assertSee('Great team');
        $this->assertSame($this->hr->id, AuditLog::query()->where('action', 'hr_survey_response_viewed')->sole()->user_id);

        // A response is only reachable under its own survey.
        $this->actingAsStaff($this->hr)->get(route('hr.surveys.response', [$this->survey(), $response]))->assertNotFound();
    }

    public function test_onboarding_surveys_go_out_once_at_day_30_and_day_90(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.surveys.defaults'));
        $buddy = User::factory()->create(['name' => 'Bea Buddy']);
        $manager = User::factory()->create(['name' => 'Mona Manager']);
        $this->person->forceFill(['reports_to_id' => $manager->id])->save();
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'joined_on' => '2027-02-09', 'buddy_id' => $buddy->id]);

        // Day 29: nothing yet.
        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));
        $this->artisan('hr:surveys')->expectsOutput('0 surveys sent.')->assertSuccessful();

        // Day 30: the joiner and the buddy.
        $this->travelTo(CarbonImmutable::parse('2027-03-11 06:00:00', 'UTC'));
        $this->artisan('hr:surveys')->expectsOutput('2 surveys sent.')->assertSuccessful();
        $this->artisan('hr:surveys')->expectsOutput('0 surveys sent.')->assertSuccessful();

        $this->assertSame('A survey is waiting for you: Your first 30 days', $this->person->unreadNotifications()->sole()->data['title']);
        $buddyBell = $buddy->unreadNotifications()->sole();
        $this->assertSame('A survey is waiting for you: Buddy check-in, day 30', $buddyBell->data['title']);
        $this->assertStringContainsString('About Sami Staff.', $buddyBell->data['body']);
        $this->assertSame($this->person->id, HrSurveyInvitation::query()->where('user_id', $buddy->id)->sole()->about_user_id);
        $this->assertSame(0, $manager->notifications()->count());

        // The next mornings repeat nothing.
        $this->travelTo(CarbonImmutable::parse('2027-03-12 06:00:00', 'UTC'));
        $this->artisan('hr:surveys')->expectsOutput('0 surveys sent.');

        // Day 90: the joiner's second survey and the manager's.
        $this->travelTo(CarbonImmutable::parse('2027-05-10 06:00:00', 'UTC'));
        $this->artisan('hr:surveys')->expectsOutput('2 surveys sent.');
        $this->artisan('hr:surveys')->expectsOutput('0 surveys sent.');

        $this->assertSame(['Your first 30 days', 'Your first 90 days'], HrSurveyInvitation::query()->where('user_id', $this->person->id)->with('survey')->orderBy('id')->get()->pluck('survey.title')->all());
        $this->assertSame('A survey is waiting for you: Manager review, day 90', $manager->unreadNotifications()->sole()->data['title']);
        $this->assertSame(4, HrSurveyInvitation::query()->count());

        $this->actingAsStaff($buddy)->get(route('hr.surveys.index'))->assertOk()->assertSee('Buddy check-in, day 30')->assertSee('Sami Staff');
    }

    public function test_the_exit_survey_goes_once_to_someone_who_resigned_and_feeds_the_exit_themes(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.surveys.defaults'));
        $profile = EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'joined_on' => '2025-01-01']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'joined_on' => '2025-01-01']);

        $this->artisan('hr:surveys')->expectsOutput('0 surveys sent.');

        $profile->update(['resigned_on' => '2027-03-09']);
        $this->artisan('hr:surveys')->expectsOutput('1 survey sent.');
        $profile->update(['left_on' => '2027-04-09']);
        $this->artisan('hr:surveys')->expectsOutput('0 surveys sent.');

        $invitation = HrSurveyInvitation::query()->with('survey.questions')->sole();
        $this->assertSame($this->person->id, $invitation->user_id);
        $this->assertSame('exit', $invitation->survey->kind);
        $this->assertSame(0, $this->other->notifications()->count());

        [$reason, $recommend] = $invitation->survey->questions->all();
        $this->actingAsStaff($this->person)->post(route('hr.surveys.submit', $invitation), ['answers' => [$reason->id => 'Career growth', $recommend->id => 'Yes']])
            ->assertSessionHas('hr_status');

        $this->assertSame(['Career growth' => 1], app(Surveys::class)->exitThemes(CarbonImmutable::parse('2027-03-10')));
        $this->actingAsStaff($this->hr)->get(route('hr.surveys.index'))->assertOk()->assertSee('Main reason for leaving')->assertSee('Career growth');

        // Thirteen months on it has dropped out of the card.
        $this->assertSame([], app(Surveys::class)->exitThemes(CarbonImmutable::parse('2028-04-11')));
    }

    public function test_a_survey_already_sent_cannot_be_removed(): void
    {
        $survey = $this->survey();
        $unsent = $this->survey();
        $this->invite($survey, $this->person);

        $this->actingAsStaff($this->person)->delete(route('hr.surveys.destroy', $unsent))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.surveys.destroy', $survey))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->delete(route('hr.surveys.destroy', $unsent))->assertSessionHas('hr_status');

        $this->assertSame([$survey->id], HrSurvey::query()->pluck('id')->all());
    }

    public function test_the_suggestion_box_keeps_no_trace_of_the_sender_and_hr_replies_in_public(): void
    {
        $this->assertSame([], array_intersect(['user_id', 'created_by', 'created_at', 'updated_at'], Schema::getColumnListing('hr_suggestions')));

        $this->actingAsStaff($this->person)->post(route('hr.suggestions.store'), ['body' => 'Hi'])->assertSessionHasErrors('body');
        $audits = AuditLog::query()->count();
        $this->actingAsStaff($this->person)->post(route('hr.suggestions.store'), ['body' => 'A quiet room for calls'])->assertSessionHas('hr_status');

        $suggestion = HrSuggestion::query()->sole();
        $this->assertSame('new', $suggestion->status);
        $this->assertSame('2027-03-10', $suggestion->posted_on->toDateString());
        $this->assertSame($audits, AuditLog::query()->count());
        $this->assertStringNotContainsString('quiet', (string) DB::table('hr_suggestions')->value('body'));
        $this->assertSame(0, DB::table('notifications')->count());

        // Until HR replies only HR reads it.
        $this->actingAsStaff($this->other)->get(route('hr.surveys.index'))->assertDontSee('A quiet room for calls');
        $this->actingAsStaff($this->hr)->get(route('hr.surveys.index'))->assertSee('Suggestions received (1)')->assertSee('A quiet room for calls');

        $this->actingAsStaff($this->person)->put(route('hr.suggestions.update', $suggestion), ['status' => 'done', 'reply' => 'Mine'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.suggestions.update', $suggestion), ['status' => 'new'])->assertSessionHasErrors('status');
        $this->actingAsStaff($this->hr)->put(route('hr.suggestions.update', $suggestion), ['status' => 'in_progress', 'reply' => 'Room 3 is being fitted out'])->assertSessionHas('hr_status');

        $this->assertSame('in_progress', $suggestion->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_suggestion_updated')->exists());
        $this->actingAsStaff($this->other)->get(route('hr.surveys.index'))->assertOk()
            ->assertSee('A quiet room for calls')
            ->assertSee('Room 3 is being fitted out')
            ->assertSee('In progress');
    }

    private function survey(bool $anonymous = false): HrSurvey
    {
        $survey = HrSurvey::factory()->create(['is_anonymous' => $anonymous]);
        HrSurveyQuestion::factory()->create(['survey_id' => $survey->id, 'position' => 1]);
        HrSurveyQuestion::factory()->text()->create(['survey_id' => $survey->id, 'position' => 2]);

        return $survey->load('questions');
    }

    /** @param  array<string, mixed>  $attributes */
    private function invite(HrSurvey $survey, User $person, array $attributes = []): HrSurveyInvitation
    {
        return HrSurveyInvitation::query()->create($attributes + [
            'survey_id' => $survey->id,
            'user_id' => $person->id,
            'send_key' => 'manual-test',
            'sent_on' => '2027-03-01',
            'closes_on' => '2027-03-31',
        ]);
    }
}
