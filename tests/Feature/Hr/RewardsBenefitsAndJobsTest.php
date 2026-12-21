<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\AuditLog;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeProfile;
use App\Models\HrBenefit;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrJobDescription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The allowances and benefits catalogue with enrolment rules, the staff file card, and job evaluation by points. */
class RewardsBenefitsAndJobsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $abroad;

    private HrGrade $low;

    private HrGrade $mid;

    private HrGrade $high;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->abroad = User::factory()->role(Role::Employee)->create(['name' => 'Ira India']);

        $this->low = HrGrade::factory()->create(['code' => 'G4', 'sort_order' => 4]);
        $this->mid = HrGrade::factory()->create(['code' => 'G5', 'sort_order' => 5]);
        $this->high = HrGrade::factory()->create(['code' => 'G6', 'sort_order' => 6]);

        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => HrCompany::factory()->create(['country' => 'AE'])->id, 'grade_id' => $this->mid->id]);
        EmployeeProfile::factory()->create(['user_id' => $this->abroad->id, 'company_id' => HrCompany::factory()->create(['country' => 'IN'])->id, 'grade_id' => $this->mid->id]);
    }

    /** @param  array<string, mixed>  $input */
    private function addBenefit(array $input): HrBenefit
    {
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.benefits.store'), [
            'name' => 'Child education allowance', 'country' => 'ae', 'grade_from_id' => $this->mid->id, 'grade_to_id' => $this->high->id,
            'amount' => '100', 'currency' => 'USD', 'frequency' => 'monthly', 'is_active' => '1', ...$input,
        ])->assertSessionHas('hr_status');

        return HrBenefit::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $input */
    private function enrol(User $actor, User $member, HrBenefit $benefit, array $input = []): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.rewards.enrolments.store'), ['member' => $member->id, 'benefit_id' => $benefit->id, 'starts_on' => '2027-04-01', ...$input]);
    }

    public function test_people_are_enrolled_only_in_benefits_that_fit_their_country_and_grade(): void
    {
        $benefit = $this->addBenefit([]);
        $this->assertSame('AE', $benefit->country);

        $this->enrol($this->hr, $this->abroad, $benefit)->assertSessionHas('hr_error');
        $this->enrol($this->hr, $this->hr, $benefit)->assertSessionHas('hr_error');
        $this->enrol($this->person, $this->person, $benefit)->assertForbidden();

        EmployeeProfile::query()->where('user_id', $this->person->id)->update(['grade_id' => $this->low->id]);
        $this->enrol($this->hr, $this->person, $benefit)->assertSessionHas('hr_error');
        EmployeeProfile::query()->where('user_id', $this->person->id)->update(['grade_id' => $this->mid->id]);

        $this->enrol($this->hr, $this->person, $benefit, ['amount' => '999'])->assertSessionHas('hr_status');
        $enrolment = EmployeeBenefit::query()->sole();
        $this->assertSame('100.00', $enrolment->amount);
        $this->assertNotSame('100.00', DB::table('employee_benefits')->value('amount'));

        $sim = $this->addBenefit(['name' => 'SIM allowance', 'country' => '', 'grade_from_id' => '', 'grade_to_id' => '', 'amount' => '50', 'is_limit' => '1']);
        $this->enrol($this->hr, $this->abroad, $sim, ['amount' => '60'])->assertSessionHas('hr_error');
        $this->enrol($this->hr, $this->abroad, $sim, ['amount' => '45.5'])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Child education allowance')->assertSee('USD 100.00');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertDontSee('Child education allowance');
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Child education allowance');

        $this->actingAsStaff($this->hr)->get(route('hr.rewards.benefits'))->assertOk()->assertSee('Sami Staff')->assertSee('SIM allowance');
        $this->assertTrue(AuditLog::query()->where('action', 'hr_sensitive_viewed')->where('entity_id', 'benefit enrolments')->exists());

        $this->actingAsStaff($this->hr)->put(route('hr.rewards.enrolments.end', $enrolment), ['ends_on' => '2027-03-01'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->put(route('hr.rewards.enrolments.end', $enrolment), ['ends_on' => '2027-04-10'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertDontSee('Child education allowance');
    }

    public function test_job_descriptions_are_scored_by_points_suggest_a_grade_compare_and_are_given_to_people(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.rewards.jobs'))->assertForbidden();

        $this->actingAsStaff($this->hr)->put(route('hr.rewards.jobs.factors'), [
            'factors' => ['knowledge' => ['label' => 'Know-how', 'max' => 200], 'problem_solving' => ['max' => 200], 'accountability' => ['max' => 200], 'communication' => ['max' => 100], 'working_conditions' => ['max' => 50]],
            'bands' => [['from' => 0, 'grade_id' => $this->low->id], ['from' => 400, 'grade_id' => $this->high->id], ['from' => 250, 'grade_id' => $this->mid->id]],
        ])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.jobs.store'), [
            'title' => 'Sales manager', 'body' => 'Leads the sales team.',
            'scores' => ['knowledge' => 250, 'problem_solving' => 150, 'accountability' => 100, 'communication' => 0, 'working_conditions' => 0],
        ])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.jobs.store'), [
            'title' => 'Sales executive', 'body' => 'Sells.',
            'scores' => ['knowledge' => 100, 'problem_solving' => 100, 'accountability' => 50, 'communication' => 50, 'working_conditions' => 0],
        ]);

        $manager = HrJobDescription::query()->where('title', 'Sales manager')->sole();
        $executive = HrJobDescription::query()->where('title', 'Sales executive')->sole();
        $this->assertSame(200, $manager->scores['knowledge']);
        $this->assertSame(450, $manager->points);
        $this->assertSame($this->high->id, $manager->suggested_grade_id);
        $this->assertSame(300, $executive->points);
        $this->assertSame($this->mid->id, $executive->suggested_grade_id);

        $this->actingAsStaff($this->hr)->get(route('hr.rewards.jobs.compare', ['a' => $executive->id, 'b' => $manager->id]))->assertOk()
            ->assertSee('Sales executive')->assertSee('Sales manager')->assertSee('Know-how')->assertSee('+150');

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.jobs.assign'), ['member' => $this->hr->id, 'jd_id' => $manager->id])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->post(route('hr.rewards.jobs.assign'), ['member' => $this->person->id, 'jd_id' => $manager->id])->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.jobs.assign'), ['member' => $this->person->id, 'jd_id' => $executive->id])->assertSessionHas('hr_status');

        $this->assertSame($executive->id, (int) EmployeeProfile::query()->where('user_id', $this->person->id)->value('jd_id'));
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Job description: Sales executive');
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.jobs'))->assertOk()->assertSee('Sales manager')->assertSee('450');
    }
}
