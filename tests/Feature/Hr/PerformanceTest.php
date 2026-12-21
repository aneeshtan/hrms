<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Performance\Ratings;
use App\Hr\Performance\Scoring;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCompetency;
use App\Models\HrAppraisalCycle;
use App\Models\HrCalibrationStep;
use App\Models\HrGoal;
use App\Models\HrPip;
use App\Models\HrRating;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Performance: cycles, goals, appraisal, calibration, 9-box, improvement plans, reports, rating import and reminders. */
class PerformanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $director;

    private User $manager;

    private User $person;

    private User $head;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->director = User::factory()->role(Role::Employee)->create(['name' => 'Dina Director']);
        $this->manager = User::factory()->role(Role::Employee)->reportsTo($this->director)->create(['name' => 'Mona Manager']);
        $this->head = User::factory()->role(Role::Employee)->create(['name' => 'Hadi Head']);
        $department = Department::factory()->headedBy($this->head)->create(['name' => 'Sales']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->inDepartment($department)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        foreach ([$this->hr, $this->director, $this->manager, $this->head, $this->person, $this->other] as $user) {
            EmployeeProfile::factory()->create(['user_id' => $user->id, 'joined_on' => '2025-01-01']);
        }
    }

    public function test_the_pages_render_for_staff_and_for_hr(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.performance.index'))->assertOk()
            ->assertSee('My goals and appraisal')
            ->assertSee('Job done')
            ->assertDontSee('Appraisal cycles')
            ->assertDontSee('Load earlier ratings');

        $this->actingAsStaff($this->hr)->get(route('hr.performance.index'))->assertOk()
            ->assertSee('Appraisal cycles')
            ->assertSee('Set up a cycle')
            ->assertSee('Rating reports')
            ->assertSee('Load earlier ratings');

        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::GOAL_SETTING);
        $this->actingAsStaff($this->person)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('My appraisal')->assertSee('Add a goal');
        $this->actingAsStaff($this->hr)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('Sami Staff\'s appraisal');
        $this->actingAsStaff($this->manager)->get(route('hr.performance.index'))->assertOk()->assertSee('My team (1)')->assertSee('9-box');
    }

    public function test_hr_sets_up_and_opens_a_cycle_and_staff_cannot(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.performance.cycles.store'), ['year' => 2027])->assertForbidden();

        $this->actingAsStaff($this->hr)->post(route('hr.performance.cycles.store'), ['year' => 2027, 'cut_off_on' => '2027-01-01'])->assertSessionHas('hr_status');
        $cycle = HrAppraisalCycle::query()->sole();
        $this->assertSame(HrAppraisalCycle::DRAFT, $cycle->status);
        $this->assertSame(70, $cycle->goal_weight);
        $this->assertSame(HrAppraisalCycle::DEFAULT_COMPETENCIES, $cycle->competencies);

        $this->actingAsStaff($this->person)->put(route('hr.performance.cycles.advance', $cycle))->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_status');

        $this->assertSame(HrAppraisalCycle::GOAL_SETTING, $cycle->fresh()->status);
        $appraisal = HrAppraisal::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(5, $appraisal->competencies()->count());
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->person->id, 'data->kind' => HrNotice::APPRAISAL_PHASE]);
    }

    public function test_the_cut_off_date_and_consultants_keep_people_out_of_a_cycle(): void
    {
        $late = User::factory()->role(Role::Employee)->create(['name' => 'Lara Late']);
        EmployeeProfile::factory()->create(['user_id' => $late->id, 'joined_on' => '2027-02-01']);
        $consultant = User::factory()->role(Role::Employee)->create(['name' => 'Carl Consultant']);
        EmployeeProfile::factory()->create(['user_id' => $consultant->id, 'joined_on' => '2025-01-01', 'employment_type' => 'consultant']);
        $cycle = HrAppraisalCycle::factory()->create(['cut_off_on' => '2027-01-01']);

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_status');

        $inCycle = $cycle->appraisals()->pluck('user_id')->all();
        $this->assertContains($this->person->id, $inCycle);
        $this->assertNotContains($late->id, $inCycle);
        $this->assertNotContains($consultant->id, $inCycle);

        $this->actingAsStaff($late)->get(route('hr.performance.index'))->assertOk()->assertSee('You are not in this cycle');
    }

    public function test_hr_edits_weights_that_must_total_100(): void
    {
        $cycle = HrAppraisalCycle::factory()->create();
        $data = ['name' => 'Appraisal 2027', 'cut_off_on' => '2027-10-01', 'goal_weight' => 60, 'competency_weight' => 30, 'competencies' => "Teamwork\nOwnership"];

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.update', $cycle), $data)->assertSessionHas('hr_error');
        $this->assertSame(70, $cycle->fresh()->goal_weight);

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.update', $cycle), [...$data, 'competency_weight' => 40])->assertSessionHas('hr_status');
        $this->assertSame(60, $cycle->fresh()->goal_weight);
        $this->assertSame(['Teamwork', 'Ownership'], $cycle->fresh()->competencies);
    }

    public function test_goal_weights_must_total_100_before_they_go_to_the_manager(): void
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::GOAL_SETTING);

        $this->actingAsStaff($this->person)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'Grow sales', 'measure' => 'Revenue', 'weight' => 60])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->person)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'Win customers', 'weight' => 30])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->person)->put(route('hr.performance.goals.submit', $appraisal))->assertSessionHas('hr_error', 'The weights of your goals add up to 90%. They must add up to 100%.');
        $this->assertSame(HrAppraisal::GOALS_DRAFT, $appraisal->fresh()->goals_status);

        $this->actingAsStaff($this->person)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'Learn', 'weight' => 10])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->person)->put(route('hr.performance.goals.submit', $appraisal))->assertSessionHas('hr_status');
        $this->assertSame(HrAppraisal::GOALS_SUBMITTED, $appraisal->fresh()->goals_status);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->manager->id, 'data->kind' => HrNotice::APPRAISAL_STEP]);
    }

    public function test_manager_approval_locks_goals_and_only_the_manager_reopens_them(): void
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::GOAL_SETTING);
        $goal = HrGoal::factory()->create(['appraisal_id' => $appraisal->id, 'weight' => 100]);
        $this->actingAsStaff($this->person)->put(route('hr.performance.goals.submit', $appraisal))->assertSessionHas('hr_status');

        $this->actingAsStaff($this->person)->put(route('hr.performance.goals.decide', $appraisal), ['decision' => 'approve'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->other)->put(route('hr.performance.goals.decide', $appraisal), ['decision' => 'approve'])->assertForbidden();
        $this->actingAsStaff($this->manager)->put(route('hr.performance.goals.decide', $appraisal), ['decision' => 'return'])->assertSessionHas('hr_error');

        $this->actingAsStaff($this->manager)->put(route('hr.performance.goals.decide', $appraisal), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $this->assertSame(HrAppraisal::GOALS_APPROVED, $appraisal->fresh()->goals_status);

        $this->actingAsStaff($this->person)->put(route('hr.performance.goals.update', $goal), ['title' => 'Changed', 'weight' => 100])->assertSessionHas('hr_error');
        $this->assertNotSame('Changed', $goal->fresh()->title);

        $this->actingAsStaff($this->manager)->put(route('hr.performance.goals.decide', $appraisal), ['decision' => 'reopen', 'comment' => 'Add a customer goal.'])->assertSessionHas('hr_status');
        $this->assertSame(HrAppraisal::GOALS_RETURNED, $appraisal->fresh()->goals_status);
        $this->assertSame('Add a customer goal.', $appraisal->fresh()->goals_comment);
        $this->actingAsStaff($this->person)->put(route('hr.performance.goals.update', $goal), ['title' => 'Changed', 'weight' => 100])->assertSessionHas('hr_status');
        $this->assertSame('Changed', $goal->fresh()->title);
    }

    public function test_nobody_but_the_manager_chain_and_hr_sees_an_appraisal(): void
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::GOAL_SETTING);

        $this->actingAsStaff($this->other)->get(route('hr.performance.show', $appraisal))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'X', 'weight' => 10])->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.performance.show', $appraisal))->assertOk();
        $this->actingAsStaff($this->director)->get(route('hr.performance.show', $appraisal))->assertOk();
        $this->actingAsStaff($this->head)->get(route('hr.performance.show', $appraisal))->assertOk();

        $this->actingAsStaff($this->manager)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'Not mine', 'weight' => 10])->assertSessionHas('hr_error');
        $this->assertSame(0, $appraisal->goals()->count());
    }

    public function test_a_goal_hangs_under_the_managers_goal_and_shows_in_the_tree(): void
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::GOAL_SETTING);
        $managerAppraisal = HrAppraisal::factory()->create(['cycle_id' => $appraisal->cycle_id, 'user_id' => $this->manager->id]);
        $managerGoal = HrGoal::factory()->create(['appraisal_id' => $managerAppraisal->id, 'title' => 'Team revenue up 10%', 'weight' => 100]);
        $elsewhere = HrAppraisal::factory()->create(['cycle_id' => HrAppraisalCycle::factory()->create(['year' => 2026])->id, 'user_id' => $this->manager->id]);
        $foreign = HrGoal::factory()->create(['appraisal_id' => $elsewhere->id, 'title' => 'Someone else']);

        $this->actingAsStaff($this->person)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'My revenue', 'weight' => 100, 'parent_id' => $foreign->id])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->post(route('hr.performance.goals.store', $appraisal), ['title' => 'My revenue', 'weight' => 100, 'parent_id' => $managerGoal->id])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->manager)->get(route('hr.performance.index'))->assertOk()
            ->assertSee('Goal tree')->assertSee('Team revenue up 10%')->assertSee('My revenue');
    }

    public function test_mid_year_check_in_notes_are_kept_by_person_and_manager(): void
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::MID_YEAR, HrAppraisal::GOALS_APPROVED);
        $goal = HrGoal::factory()->create(['appraisal_id' => $appraisal->id, 'weight' => 100]);

        $this->actingAsStaff($this->person)->put(route('hr.performance.check-in', $appraisal), ['notes' => [$goal->id => 'Half way there']])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->manager)->put(route('hr.performance.check-in', $appraisal), ['notes' => [$goal->id => 'Agreed, on track']])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->director)->put(route('hr.performance.check-in', $appraisal), ['notes' => [$goal->id => 'Not allowed']])->assertSessionHas('hr_error');

        $goal->refresh();
        $this->assertSame('Half way there', $goal->mid_self_note);
        $this->assertSame('Agreed, on track', $goal->mid_manager_note);
        $this->assertStringNotContainsString('Half way', (string) DB::table('hr_goals')->value('mid_self_note'));
    }

    public function test_ratings_of_four_or_more_need_evidence_and_self_comes_before_manager(): void
    {
        [$appraisal, $goals] = $this->appraisalReadyToRate();
        $competencies = $appraisal->competencies()->get();

        $this->actingAsStaff($this->manager)->put(route('hr.performance.rate-manager', $appraisal), $this->ratings($goals, $competencies, 3.0, 3.0) + ['submit' => '1'])
            ->assertSessionHas('hr_error', 'The person rates themselves first. Their self rating has not been sent yet.');

        $this->actingAsStaff($this->person)->put(route('hr.performance.rate-self', $appraisal), $this->ratings($goals, $competencies, 4.5, 3.0, comment: false) + ['submit' => '1'])
            ->assertSessionHas('hr_error');
        $this->assertNull($appraisal->fresh()->self_submitted_at);
        $this->assertNull($goals[0]->fresh()->self_rating);

        $this->actingAsStaff($this->person)->put(route('hr.performance.rate-self', $appraisal), $this->ratings($goals, $competencies, 6, 3.0) + ['submit' => '1'])
            ->assertSessionHas('hr_error');

        $this->actingAsStaff($this->person)->put(route('hr.performance.rate-self', $appraisal), $this->ratings($goals, $competencies, 4.5, 3.0) + ['submit' => '1'])
            ->assertSessionHas('hr_status');
        $this->assertNotNull($appraisal->fresh()->self_submitted_at);

        $this->actingAsStaff($this->person)->put(route('hr.performance.rate-manager', $appraisal), $this->ratings($goals, $competencies, 5, 5) + ['submit' => '1'])
            ->assertSessionHas('hr_error');
        $this->assertNull($appraisal->fresh()->manager_submitted_at);
    }

    public function test_the_manager_rating_gives_the_overall_rating_rounded_half_up(): void
    {
        [$appraisal, $goals] = $this->appraisalReadyToRate();
        $competencies = $appraisal->competencies()->get();
        $this->actingAsStaff($this->person)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('Rate yourself')->assertSee('Outstanding');
        $this->actingAsStaff($this->person)->put(route('hr.performance.rate-self', $appraisal), $this->ratings($goals, $competencies, 3.0, 3.0) + ['submit' => '1'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->manager)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('Your ratings as manager')->assertSee('Evidence for the goal.');

        // Goals 3.0 (weight 50) and 4.0 (weight 50) average 3.5; competencies 3.0. 3.5 x 70% + 3.0 x 30% = 3.35, which rounds to 3.4.
        $input = $this->ratings($goals, $competencies, 3.0, 3.0);
        $input['goals'][$goals[1]->id] = ['rating' => '4.0', 'comment' => 'Signed 12 new accounts.'];
        $this->actingAsStaff($this->manager)->put(route('hr.performance.rate-manager', $appraisal), $input + ['submit' => '1'])->assertSessionHas('hr_status');

        $appraisal->refresh();
        $this->assertSame(3.4, $appraisal->overall_rating);
        $this->assertSame(3.4, $appraisal->calibrated_rating);
        $this->assertSame('rm', $appraisal->calibration_level);
    }

    public function test_round_half_up_is_exact(): void
    {
        $this->assertSame(3.3, Scoring::roundHalfUp(3.25));
        $this->assertSame(3.4, Scoring::roundHalfUp(3.35));
        $this->assertSame(2.1, Scoring::roundHalfUp(2.05));
        $this->assertSame(3.4, Scoring::roundHalfUp('3.35'));
        $this->assertSame(3.2, Scoring::roundHalfUp(3.24));
        $this->assertSame(5.0, Scoring::roundHalfUp(4.95));

        $this->assertSame(3.4, Scoring::overall([['rating' => 3.0, 'weight' => 50], ['rating' => 4.0, 'weight' => 50]], [3.0, 3.0], 70, 30));
        $this->assertSame(2.1, Scoring::overall([['rating' => 2.0, 'weight' => 100]], [2.0, 2.0, 2.5, 2.0, 2.0], 50, 50));
        $this->assertSame(3.1, Scoring::overall([['rating' => 3.5, 'weight' => 100]], [2.5, 3.0], 50, 50));
    }

    public function test_calibration_passes_level_by_level_keeping_history(): void
    {
        $appraisal = $this->ratedAppraisal(3.4);

        $this->actingAsStaff($this->person)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '5'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->director)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.4'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->manager)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.4'])->assertSessionHas('hr_error', 'Set the person\'s potential: low, medium or high.');

        $this->actingAsStaff($this->manager)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.4', 'potential' => 'high'])->assertSessionHas('hr_status');
        $this->assertSame('second', $appraisal->fresh()->calibration_level);

        $this->actingAsStaff($this->director)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.8'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->director)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.8', 'reason' => 'Carried the team in Q4.'])->assertSessionHas('hr_status');
        $this->assertSame('hod', $appraisal->fresh()->calibration_level);

        $this->actingAsStaff($this->head)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.8'])->assertSessionHas('hr_status');
        $this->assertSame('hr', $appraisal->fresh()->calibration_level);

        $this->actingAsStaff($this->hr)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '3.8'])->assertSessionHas('hr_status');

        $appraisal->refresh();
        $this->assertSame('done', $appraisal->calibration_level);
        $this->assertSame(3.8, $appraisal->calibrated_rating);
        $this->assertSame('high', $appraisal->potential);
        $this->assertNotNull($appraisal->hr_confirmed_at);

        $steps = HrCalibrationStep::query()->orderBy('id')->get();
        $this->assertSame(['rm', 'second', 'hod', 'hr'], $steps->pluck('level')->all());
        $this->assertSame(3.4, $steps[1]->rating_before);
        $this->assertSame(3.8, $steps[1]->rating_after);
        $this->assertSame('Carried the team in Q4.', $steps[1]->reason);
        $this->assertSame($this->director->id, $steps[1]->actor_id);

        $this->actingAsStaff($this->director)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('Carried the team in Q4.');
        $this->actingAsStaff($this->manager)->get(route('hr.performance.index'))->assertOk()->assertSee('High potential');
    }

    public function test_a_rating_above_four_needs_hr_confirmation_before_closing_and_closing_writes_ratings(): void
    {
        $appraisal = $this->ratedAppraisal(4.4);
        $other = HrAppraisal::factory()->create(['cycle_id' => $appraisal->cycle_id, 'user_id' => $this->other->id, 'calibrated_rating' => 3.0, 'calibration_level' => 'done', 'manager_submitted_at' => now()]);
        $cycle = $appraisal->cycle;

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_error');
        $this->assertSame(HrAppraisalCycle::CALIBRATION, $cycle->fresh()->status);
        $this->assertSame(0, HrRating::query()->count());
        $this->actingAsStaff($this->hr)->get(route('hr.performance.index'))->assertSee('Waiting for HR\'s calibration confirmation (1)', false);

        $appraisal->update(['calibration_level' => 'hr']);
        $this->actingAsStaff($this->hr)->post(route('hr.performance.calibrate', $appraisal), ['rating' => '4.4', 'potential' => 'medium'])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_status');
        $this->assertSame(HrAppraisalCycle::CLOSED, $cycle->fresh()->status);

        $rating = HrRating::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(2027, $rating->year);
        $this->assertSame(4.4, $rating->rating);
        $this->assertSame(HrRating::APPRAISAL, $rating->source);
        $this->assertSame($appraisal->id, $rating->appraisal_id);
        $this->assertSame(4.4, $appraisal->fresh()->final_rating);
        $this->assertSame(3.0, $other->fresh()->final_rating);

        $ratings = app(Ratings::class);
        $this->assertSame(4.4, $ratings->finalFor($this->person, 2027));
        $this->assertNull($ratings->finalFor($this->manager, 2027));
        $this->assertSame([$this->person->id => 4.4, $this->other->id => 3.0], $ratings->forYear(2027)->sortKeys()->all());

        $this->actingAsStaff($this->person)->get(route('hr.performance.index'))->assertOk()->assertSee('4.4 Exceeds');
    }

    public function test_an_improvement_plan_is_seen_only_by_hr_the_person_and_their_manager_chain_and_each_look_is_audited(): void
    {
        $appraisal = $this->ratedAppraisal(1.8);
        $appraisal->update(['calibration_level' => 'done']);

        $this->actingAsStaff($this->manager)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('For improvement plan consideration');
        $this->actingAsStaff($this->manager)->post(route('hr.performance.pip.decide', $appraisal), ['decision' => 'pip', 'objectives' => 'X'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->post(route('hr.performance.pip.decide', $appraisal), ['decision' => 'no_pip'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->head)->post(route('hr.performance.pip.decide', $appraisal), ['decision' => 'pip'])->assertSessionHas('hr_error', 'Write the objectives of the improvement plan.');

        $this->actingAsStaff($this->head)->post(route('hr.performance.pip.decide', $appraisal), [
            'decision' => 'pip', 'objectives' => 'Close five deals a month', 'support' => 'Weekly coaching', 'review_dates' => ['2027-04-10', '2027-05-10'],
        ])->assertSessionHas('hr_status');

        $pip = HrPip::query()->sole();
        $this->assertSame('pip', $appraisal->fresh()->pip_decision);
        $this->assertStringNotContainsString('five deals', (string) DB::table('hr_pips')->value('objectives'));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->person->id, 'data->kind' => HrNotice::PIP_STARTED]);

        $this->actingAsStaff($this->head)->get(route('hr.performance.pips.show', $pip))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('hr.performance.pips.show', $pip))->assertForbidden();

        $this->actingAsStaff($this->person)->get(route('hr.performance.pips.show', $pip))->assertOk()->assertSee('Close five deals a month');
        $this->assertSame(0, AuditLog::query()->where('action', 'hr_sensitive_viewed')->count());

        foreach ([$this->manager, $this->director, $this->hr] as $viewer) {
            $this->actingAsStaff($viewer)->get(route('hr.performance.pips.show', $pip))->assertOk()->assertSee('Close five deals a month');
        }

        $views = AuditLog::query()->where('action', 'hr_sensitive_viewed')->where('entity_type', 'hr_pip')->get();
        $this->assertSame([$this->manager->id, $this->director->id, $this->hr->id], $views->pluck('user_id')->map(fn ($id): int => (int) $id)->all());

        $this->actingAsStaff($this->person)->put(route('hr.performance.pips.update', $pip), ['outcome' => 'completed'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->manager)->put(route('hr.performance.pips.update', $pip), ['outcome' => 'completed', 'outcome_note' => 'Met every objective'])->assertSessionHas('hr_status');
        $this->assertSame('completed', $pip->fresh()->outcome);
    }

    public function test_reminders_go_out_seven_three_and_one_day_before_once_each(): void
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::APPRAISAL, HrAppraisal::GOALS_APPROVED);
        $appraisal->cycle->update(['self_due_on' => '2027-03-17']);
        $reminders = fn (): int => DB::table('notifications')->where('notifiable_id', $this->person->id)->where('data->kind', HrNotice::APPRAISAL_REMINDER)->count();

        $this->artisan('hr:appraisal-reminders')->assertSuccessful();
        $this->assertSame(1, $reminders());

        $this->artisan('hr:appraisal-reminders')->assertSuccessful();
        $this->assertSame(1, $reminders());

        $this->travelTo(CarbonImmutable::parse('2027-03-12 06:00:00', 'UTC'));
        $this->artisan('hr:appraisal-reminders')->assertSuccessful();
        $this->assertSame(1, $reminders());

        $this->travelTo(CarbonImmutable::parse('2027-03-14 06:00:00', 'UTC'));
        $this->artisan('hr:appraisal-reminders')->assertSuccessful();
        $this->artisan('hr:appraisal-reminders')->assertSuccessful();
        $this->assertSame(2, $reminders());

        $appraisal->update(['self_submitted_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2027-03-16 06:00:00', 'UTC'));
        $this->artisan('hr:appraisal-reminders')->assertSuccessful();
        $this->assertSame(2, $reminders());
    }

    public function test_hr_imports_earlier_ratings_after_a_check_and_staff_cannot(): void
    {
        HrRating::factory()->create(['user_id' => $this->manager->id, 'year' => 2025, 'rating' => 3.5, 'source' => HrRating::APPRAISAL]);
        $csv = "email,year,rating\n{$this->person->email},2026,3.25\n{$this->other->email},2026,6\nnobody@example.test,2026,3\n{$this->manager->email},2025,4\n{$this->hr->email},2026,4\n";
        $file = fn () => UploadedFile::fake()->createWithContent('ratings.csv', $csv);

        $this->actingAsStaff($this->person)->post(route('hr.performance.ratings.check'), ['file' => $file()])->assertForbidden();

        $response = $this->actingAsStaff($this->hr)->post(route('hr.performance.ratings.check'), ['file' => $file()])->assertOk()
            ->assertSee('Give a rating from 1 to 5')
            ->assertSee('No HRMS account with this email')
            ->assertSee('came from an appraisal')
            ->assertSee('You cannot load your own rating')
            ->assertSee('Save 1 rating');
        $this->assertSame(1, HrRating::query()->count());

        $token = $response->viewData('token');
        $this->actingAsStaff($this->hr)->post(route('hr.performance.ratings.apply'), ['token' => $token])->assertSessionHas('hr_status');

        $imported = HrRating::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(3.3, $imported->rating);
        $this->assertSame(HrRating::IMPORTED, $imported->source);
        $this->assertSame(3.5, HrRating::query()->where('user_id', $this->manager->id)->value('rating') + 0.0);

        $this->actingAsStaff($this->hr)->post(route('hr.performance.ratings.apply'), ['token' => $token])->assertSessionHas('hr_error');
    }

    public function test_reports_show_completion_and_distribution(): void
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CLOSED)->create(['year' => 2026]);

        foreach ([$this->person, $this->manager, $this->other] as $user) {
            HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $user->id]);
        }

        HrRating::factory()->create(['user_id' => $this->person->id, 'year' => 2026, 'rating' => 4.2]);
        HrRating::factory()->create(['user_id' => $this->manager->id, 'year' => 2026, 'rating' => 2.0]);

        $this->actingAsStaff($this->hr)->get(route('hr.performance.index', ['year' => 2026]))->assertOk()
            ->assertSee('Rating reports 2026')
            ->assertSee('2 of 3 people have a final rating for 2026.')
            ->assertSee('Completion by department')
            ->assertSee('Sales')
            ->assertSee('<svg', false)
            ->assertSee('4–4.9');
    }

    /** An appraisal of the person in a cycle at the given phase. */
    private function appraisalInPhase(string $phase, string $goalsStatus = HrAppraisal::GOALS_DRAFT): HrAppraisal
    {
        $cycle = HrAppraisalCycle::factory()->phase($phase)->create();
        $appraisal = HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $this->person->id, 'goals_status' => $goalsStatus]);

        foreach ($cycle->competencies as $name) {
            $appraisal->competencies()->create(['name' => $name]);
        }

        return $appraisal;
    }

    /**
     * An appraisal in the appraisal phase with two approved goals of 50% each.
     *
     * @return array{0: HrAppraisal, 1: list<HrGoal>}
     */
    private function appraisalReadyToRate(): array
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::APPRAISAL, HrAppraisal::GOALS_APPROVED);
        $goals = [
            HrGoal::factory()->create(['appraisal_id' => $appraisal->id, 'weight' => 50]),
            HrGoal::factory()->create(['appraisal_id' => $appraisal->id, 'weight' => 50]),
        ];

        return [$appraisal, $goals];
    }

    /** An appraisal in calibration with the manager's rating sent and waiting at the manager's level. */
    private function ratedAppraisal(float $rating): HrAppraisal
    {
        $appraisal = $this->appraisalInPhase(HrAppraisalCycle::CALIBRATION, HrAppraisal::GOALS_APPROVED);
        $appraisal->update([
            'self_submitted_at' => now(),
            'manager_submitted_at' => now(),
            'manager_rated_by' => $this->manager->id,
            'overall_rating' => $rating,
            'calibrated_rating' => $rating,
            'calibration_level' => 'rm',
        ]);

        return $appraisal->fresh();
    }

    /**
     * Form input rating every goal and competency.
     *
     * @param  list<HrGoal>  $goals
     * @param  iterable<int, HrAppraisalCompetency>  $competencies
     * @return array<string, mixed>
     */
    private function ratings(array $goals, iterable $competencies, float $goalRating, float $competencyRating, bool $comment = true): array
    {
        $input = ['goals' => [], 'competencies' => []];

        foreach ($goals as $goal) {
            $input['goals'][$goal->id] = ['rating' => (string) $goalRating, 'comment' => $comment ? 'Evidence for the goal.' : ''];
        }

        foreach ($competencies as $competency) {
            $input['competencies'][$competency->id] = ['rating' => (string) $competencyRating, 'comment' => $comment ? 'Evidence for the competency.' : ''];
        }

        return $input;
    }
}
