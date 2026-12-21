<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Performance\Calibration;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\HrRating;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Calibration needs more than one pair of eyes: one HR person cannot walk a rating through every level alone, and a
 * cycle closes only when every appraisal is fully calibrated or closed without a rating.
 */
class PerformanceCalibrationGuardsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $hrManager;

    private User $director;

    private User $head;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->director = User::factory()->role(Role::Employee)->create(['name' => 'Dina Director']);
        $this->hrManager = User::factory()->role(Role::HumanResources)->reportsTo($this->director)->create(['name' => 'Rami HR Manager']);
        $this->head = User::factory()->role(Role::Employee)->create(['name' => 'Hadi Head']);
        $department = Department::factory()->headedBy($this->head)->create(['name' => 'People']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->hrManager)->inDepartment($department)->create(['name' => 'Sami Staff']);

        foreach ([$this->hr, $this->director, $this->hrManager, $this->head, $this->person] as $user) {
            EmployeeProfile::factory()->create(['user_id' => $user->id, 'joined_on' => '2025-01-01']);
        }
    }

    public function test_an_hr_person_who_is_the_manager_cannot_step_through_the_other_levels_or_confirm_as_hr(): void
    {
        $appraisal = $this->rated($this->person, $this->hrManager, 4.4);

        $this->calibrate($this->hrManager, $appraisal, ['rating' => '4.4', 'potential' => 'high'])->assertSessionHas('hr_status');
        $this->assertSame('second', $appraisal->fresh()->calibration_level);

        $this->calibrate($this->hrManager, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_error', 'This rating is with the second-level manager now.');
        $this->calibrate($this->hr, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_error');
        $this->assertSame('second', $appraisal->fresh()->calibration_level);

        $this->calibrate($this->director, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_status');
        $this->calibrate($this->hrManager, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_error');
        $this->calibrate($this->head, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_status');
        $this->assertSame('hr', $appraisal->fresh()->calibration_level);

        $this->calibrate($this->hrManager, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_error', 'You gave the manager\'s rating or an earlier calibration step on this appraisal. Another HR person must confirm it.');
        $this->assertNull($appraisal->fresh()->hr_confirmed_at);
        $this->assertTrue(app(Calibration::class)->waitingFor($this->hrManager, $appraisal->cycle)->isEmpty());
        $this->assertSame([$appraisal->id], app(Calibration::class)->waitingFor($this->hr, $appraisal->cycle)->pluck('id')->all());

        $this->calibrate($this->hr, $appraisal, ['rating' => '4.4'])->assertSessionHas('hr_status');
        $appraisal->refresh();
        $this->assertSame('done', $appraisal->calibration_level);
        $this->assertSame($this->hr->id, $appraisal->hr_confirmed_by);
        $this->assertSame(['rm' => $this->hrManager->id, 'second' => $this->director->id, 'hod' => $this->head->id, 'hr' => $this->hr->id], $appraisal->calibrationSteps()->pluck('actor_id', 'level')->all());
    }

    public function test_hr_who_rated_someone_without_a_manager_cannot_also_confirm_the_rating(): void
    {
        $loner = User::factory()->role(Role::Employee)->create(['name' => 'Lina Loner']);
        EmployeeProfile::factory()->create(['user_id' => $loner->id, 'joined_on' => '2025-01-01']);
        $appraisal = $this->rated($loner, $this->hr, 4.6, 'hr');

        $this->calibrate($this->hr, $appraisal, ['rating' => '4.6', 'potential' => 'high'])->assertSessionHas('hr_error');
        $this->assertNull($appraisal->fresh()->hr_confirmed_at);

        $this->calibrate($this->hrManager, $appraisal, ['rating' => '4.6', 'potential' => 'high'])->assertSessionHas('hr_status');
        $this->assertSame($this->hrManager->id, $appraisal->fresh()->hr_confirmed_by);
    }

    public function test_nobody_calibrates_their_own_appraisal_even_in_hr(): void
    {
        $appraisal = $this->rated($this->hrManager, $this->director, 3.5, 'hr');

        $this->calibrate($this->hrManager, $appraisal, ['rating' => '3.5', 'potential' => 'medium'])->assertSessionHas('hr_error', 'Nobody calibrates their own rating.');
        $this->assertSame('hr', $appraisal->fresh()->calibration_level);
    }

    public function test_hr_stands_in_for_a_level_with_nobody_in_it_and_that_is_recorded(): void
    {
        $appraisal = $this->rated($this->person, $this->hrManager, 3.6, 'second');
        $this->director->update(['is_active' => false]);

        $this->calibrate($this->head, $appraisal, ['rating' => '3.6'])->assertSessionHas('hr_error');
        $this->calibrate($this->hrManager, $appraisal, ['rating' => '3.6'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('Confirm in their place and pass on');

        $this->calibrate($this->hr, $appraisal, ['rating' => '3.6'])->assertSessionHas('hr_status');
        $step = $appraisal->calibrationSteps()->sole();
        $this->assertSame('second', $step->level);
        $this->assertSame($this->hr->id, $step->actor_id);
        $this->assertStringStartsWith('HR acted in place of the second-level manager', (string) $step->reason);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_rating_calibrated')->where('entity_id', $appraisal->id)->sole()->context['in_place_of_level']);

        $this->calibrate($this->head, $appraisal, ['rating' => '3.6'])->assertSessionHas('hr_status');
        $this->calibrate($this->hr, $appraisal, ['rating' => '3.6'])->assertSessionHas('hr_error');
        $this->assertSame('hr', $appraisal->fresh()->calibration_level);
    }

    public function test_a_cycle_does_not_close_while_an_appraisal_is_part_way_through_calibration(): void
    {
        $appraisal = $this->rated($this->person, $this->hrManager, 3.2, 'second');
        $cycle = $appraisal->cycle;
        $other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
        $finished = HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $other->id, 'manager_submitted_at' => now(), 'calibrated_rating' => 3.0, 'calibration_level' => 'done']);

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))
            ->assertSessionHas('hr_error', '1 appraisal is not fully calibrated: Sami Staff. Finish their calibration or close them without a rating before closing the cycle.');
        $this->assertSame(HrAppraisalCycle::CALIBRATION, $cycle->fresh()->status);
        $this->assertSame(0, HrRating::query()->count());
        $this->assertNull($appraisal->fresh()->final_rating);

        $this->closeWithoutRating($this->person, $appraisal, 'Rating myself out.')->assertForbidden();
        $this->closeWithoutRating($this->hr, $appraisal, '')->assertSessionHasErrors('reason');
        $this->closeWithoutRating($this->hr, $finished, 'Not needed.')->assertSessionHas('hr_error');
        $this->closeWithoutRating($this->hr, $appraisal, 'On long sick leave for most of the year.')->assertSessionHas('hr_status');

        $appraisal->refresh();
        $this->assertSame('closed', $appraisal->calibration_level);
        $this->assertNull($appraisal->calibrated_rating);
        $this->assertSame('On long sick leave for most of the year.', $appraisal->calibrationSteps()->where('level', 'closed')->sole()->reason);
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_appraisal_closed_without_rating')->count());
        $this->calibrate($this->director, $appraisal, ['rating' => '3.2'])->assertSessionHas('hr_error', 'This appraisal was closed without a rating.');
        $this->actingAsStaff($this->hr)->get(route('hr.performance.show', $appraisal))->assertOk()->assertSee('Closed without a rating');

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_status');
        $this->assertSame(HrAppraisalCycle::CLOSED, $cycle->fresh()->status);
        $this->assertNull(HrRating::query()->where('user_id', $this->person->id)->first());
        $this->assertNull($appraisal->fresh()->final_rating);
        $this->assertSame(3.0, HrRating::query()->where('user_id', $other->id)->sole()->rating);
    }

    public function test_an_appraisal_never_rated_also_holds_up_closing(): void
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CALIBRATION)->create();
        HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $this->person->id]);

        $this->actingAsStaff($this->hr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_error');
        $this->assertSame(HrAppraisalCycle::CALIBRATION, $cycle->fresh()->status);
    }

    /** An appraisal in calibration with the manager's rating sent by the rater, waiting at the given level. */
    private function rated(User $person, User $rater, float $rating, string $level = 'rm'): HrAppraisal
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CALIBRATION)->create();

        return HrAppraisal::factory()->create([
            'cycle_id' => $cycle->id,
            'user_id' => $person->id,
            'goals_status' => HrAppraisal::GOALS_APPROVED,
            'self_submitted_at' => now(),
            'manager_submitted_at' => now(),
            'manager_rated_by' => $rater->id,
            'overall_rating' => $rating,
            'calibrated_rating' => $rating,
            'calibration_level' => $level,
            'potential' => $level === 'rm' ? null : 'medium',
        ])->fresh();
    }

    /** @param  array<string, string>  $input */
    private function calibrate(User $actor, HrAppraisal $appraisal, array $input): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.performance.calibrate', $appraisal), $input);
    }

    private function closeWithoutRating(User $actor, HrAppraisal $appraisal, string $reason): TestResponse
    {
        return $this->actingAsStaff($actor)->put(route('hr.performance.close-without-rating', $appraisal), ['reason' => $reason]);
    }
}
