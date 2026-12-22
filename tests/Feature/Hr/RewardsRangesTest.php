<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Org\Pay;
use App\Hr\Rewards\PayPosition;
use App\Hr\Rewards\SalaryRanges;
use App\Models\AuditLog;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrMinimumWage;
use App\Models\HrSalaryRange;
use App\Models\HrSalaryRangeSet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Salary range sets with a second approver, which range is in force, compa-ratio, minimum wage flags and range files. */
class RewardsRangesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $person;

    private HrCompany $company;

    private HrGrade $grade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE']);
        $this->grade = HrGrade::factory()->create(['code' => 'G5', 'name' => 'Grade 5']);

        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'joined_on' => '2025-01-06']);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'basic' => '3000.00', 'housing' => '1000.00']);
    }

    /** @param  array<string, mixed>  $range */
    private function approvedSet(string $from, array $range = [], ?array $companyRange = null): HrSalaryRangeSet
    {
        $set = HrSalaryRangeSet::factory()->approved()->create(['effective_on' => $from]);
        HrSalaryRange::factory()->create(['range_set_id' => $set->id, 'grade_id' => $this->grade->id, ...$range]);

        if ($companyRange !== null) {
            HrSalaryRange::factory()->create(['range_set_id' => $set->id, 'grade_id' => $this->grade->id, 'company_id' => $this->company->id, ...$companyRange]);
        }

        return $set;
    }

    public function test_a_range_set_is_approved_by_someone_other_than_its_preparer(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.store'), ['name' => 'Ranges 2027', 'effective_on' => '2027-01-01'])->assertRedirect();
        $set = HrSalaryRangeSet::query()->sole();
        $this->assertSame($this->hr->id, $set->prepared_by);

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.ranges.store', $set), ['grade_id' => $this->grade->id, 'currency' => 'USD', 'min' => 5000, 'mid' => 4000, 'max' => 6000])
            ->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.ranges.store', $set), ['grade_id' => $this->grade->id, 'currency' => 'usd', 'min' => 3000, 'mid' => 4000, 'max' => 5000])
            ->assertSessionHas('hr_status');
        $this->assertSame('USD', HrSalaryRange::query()->sole()->currency);

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.approve', $set))->assertSessionHas('hr_error');
        $this->assertSame(HrSalaryRangeSet::DRAFT, $set->refresh()->status);
        $this->assertNull(SalaryRanges::rangeFor($this->company, $this->grade));

        $this->actingAsStaff($this->person)->post(route('hr.rewards.range-sets.approve', $set))->assertForbidden();

        $groupHrWithoutPay = User::factory()->role(Role::HumanResources)->create(['name' => 'Nadia NoPay']);
        HrAccessGrant::factory()->holder($groupHrWithoutPay)->create();
        $this->actingAsStaff($groupHrWithoutPay)->post(route('hr.rewards.range-sets.approve', $set))->assertForbidden();
        $this->assertSame(HrSalaryRangeSet::DRAFT, $set->refresh()->status);

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.range-sets.approve', $set))->assertSessionHas('hr_status');
        $this->assertSame(HrSalaryRangeSet::APPROVED, $set->refresh()->status);
        $this->assertSame($this->secondHr->id, $set->approved_by);
        $this->assertSame(4000.0, SalaryRanges::rangeFor($this->company, $this->grade)['mid']);

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.ranges.store', $set), ['grade_id' => $this->grade->id, 'currency' => 'USD', 'min' => 1, 'mid' => 2, 'max' => 3])
            ->assertSessionHas('hr_error');
        $this->assertTrue(AuditLog::query()->where('action', 'hr_range_set_approved')->exists());
    }

    public function test_range_for_uses_the_latest_approved_set_in_force_and_prefers_the_company_range(): void
    {
        $this->approvedSet('2026-01-01', ['mid_monthly' => '3800.00']);
        $this->approvedSet('2027-01-01', ['mid_monthly' => '5000.00', 'max_monthly' => '6000.00'], ['mid_monthly' => '4500.00']);
        HrSalaryRange::factory()->create(['range_set_id' => HrSalaryRangeSet::factory()->create(['effective_on' => '2027-03-01'])->id, 'grade_id' => $this->grade->id, 'mid_monthly' => '9999.00', 'max_monthly' => '9999.00']);
        $this->approvedSet('2027-06-01', ['mid_monthly' => '7777.00', 'max_monthly' => '9000.00']);
        $otherCompany = HrCompany::factory()->create(['country' => 'IN']);

        $this->assertSame(['currency' => 'USD', 'min' => 3000.0, 'mid' => 4500.0, 'max' => 5000.0], SalaryRanges::rangeFor($this->company, $this->grade));
        $this->assertSame(5000.0, SalaryRanges::rangeFor($otherCompany, $this->grade)['mid']);
        $this->assertSame(5000.0, SalaryRanges::rangeFor(null, $this->grade)['mid']);
        $this->assertNull(SalaryRanges::rangeFor($this->company, null));
        $this->assertSame(3800.0, SalaryRanges::rangeFor($this->company, $this->grade, CarbonImmutable::parse('2026-06-01'))['mid']);
    }

    public function test_compa_ratio_and_flags_below_range_and_below_minimum_wage(): void
    {
        $this->approvedSet('2027-01-01', ['min_monthly' => '4200.00', 'mid_monthly' => '5000.00', 'max_monthly' => '6000.00']);
        HrMinimumWage::query()->create(['country' => 'AE', 'currency' => 'USD', 'monthly_amount' => '4500.00', 'effective_on' => '2027-01-01']);
        $this->person->load('employeeProfile.company', 'employeeProfile.grade');

        $position = app(PayPosition::class)->of($this->person, app(Pay::class)->current($this->person));
        $this->assertSame(0.8, $position['compa_ratio']);
        $this->assertSame(['below_min', 'below_minimum_wage'], $position['flags']);

        EmployeePay::factory()->create(['user_id' => $this->person->id, 'effective_on' => '2027-02-01', 'basic' => '5500.00', 'housing' => '1000.00']);
        $position = app(PayPosition::class)->of($this->person, app(Pay::class)->current($this->person));
        $this->assertSame(1.3, $position['compa_ratio']);
        $this->assertSame(['above_max'], $position['flags']);

        $this->actingAsStaff($this->person)->get(route('hr.rewards.pay-position'))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.pay-position'))->assertOk()
            ->assertSee('Sami Staff')->assertSee('1.30')->assertSee('Above the range');

        $viewed = AuditLog::query()->where('action', Pay::VIEWED)->where('entity_type', 'hr_rewards')->get();
        $this->assertCount(1, $viewed);
        $this->assertSame('everyone on staff', $viewed->first()->entity_id);
    }

    public function test_a_range_file_is_checked_before_anything_is_saved(): void
    {
        $set = HrSalaryRangeSet::factory()->create(['prepared_by' => $this->hr->id]);
        $csv = "grade_code,company,city_tier,currency,min,mid,max\n"
            ."G5,Westwind Gulf,,USD,3000,4000,5000\n"
            ."G9,,,USD,1000,2000,3000\n"
            ."G5,,,USD,5000,4000,6000\n"
            ."G5,Nowhere Ltd,,USD,1,2,3\n";

        $response = $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.check', $set), ['file' => UploadedFile::fake()->createWithContent('ranges.csv', $csv)])
            ->assertOk()->assertSee('No grade has this code')->assertSee('No company or branch has this name')->assertSee('The minimum cannot be above the midpoint');
        $this->assertSame(0, HrSalaryRange::query()->count());

        $token = $response->viewData('token');
        $this->assertIsString($token);
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.range-sets.apply', $set), ['token' => $token])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.apply', $set), ['token' => $token])->assertSessionHas('hr_status');

        $range = HrSalaryRange::query()->sole();
        $this->assertSame($this->company->id, $range->company_id);
        $this->assertSame('4000.00', $range->mid_monthly);

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.check', $set), ['file' => UploadedFile::fake()->createWithContent('ranges.csv', "grade,amount\nG5,1\n")])
            ->assertSessionHas('hr_error');
    }

    public function test_whoever_changes_a_draft_set_becomes_its_preparer_and_cannot_approve_it(): void
    {
        $set = HrSalaryRangeSet::factory()->create(['prepared_by' => $this->hr->id]);
        HrSalaryRange::factory()->create(['range_set_id' => $set->id, 'grade_id' => $this->grade->id]);

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.ranges.store', $set), ['grade_id' => $this->grade->id, 'currency' => 'USD', 'min' => 1000, 'mid' => 2000, 'max' => 3000])
            ->assertSessionHas('hr_status');
        $this->assertSame($this->secondHr->id, $set->refresh()->prepared_by);
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.range-sets.approve', $set))->assertSessionHas('hr_error');
        $this->assertSame(HrSalaryRangeSet::DRAFT, $set->refresh()->status);

        $csv = "grade_code,company,city_tier,currency,min,mid,max\nG5,Westwind Gulf,,USD,3000,4000,5000\n";
        $token = $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.check', $set), ['file' => UploadedFile::fake()->createWithContent('ranges.csv', $csv)])->assertOk()->viewData('token');
        $this->assertSame($this->secondHr->id, $set->refresh()->prepared_by);
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.apply', $set), ['token' => $token])->assertSessionHas('hr_status');
        $this->assertSame($this->hr->id, $set->refresh()->prepared_by);
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.range-sets.approve', $set))->assertSessionHas('hr_error');

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.range-sets.approve', $set))->assertSessionHas('hr_status');
        $this->assertSame(HrSalaryRangeSet::APPROVED, $set->refresh()->status);
    }

    public function test_the_rewards_pages_are_for_hr_only(): void
    {
        $set = $this->approvedSet('2027-01-01');

        foreach ([route('hr.rewards.index'), route('hr.rewards.range-sets.show', $set), route('hr.rewards.benefits'), route('hr.rewards.letters.index'), route('hr.rewards.jobs')] as $url) {
            $this->actingAsStaff($this->person)->get($url)->assertForbidden();
        }

        $this->actingAsStaff($this->person)->post(route('hr.rewards.range-sets.store'), ['name' => 'Mine', 'effective_on' => '2027-01-01'])->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.rewards.wages.store'), ['country' => 'AE', 'currency' => 'USD', 'monthly_amount' => 1, 'effective_on' => '2027-01-01'])->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee('Rewards');

        $this->actingAsStaff($this->hr)->get(route('hr.rewards.index'))->assertOk()
            ->assertSee('Salary ranges')->assertSee('Minimum wages')->assertSee('Compensation reviews')->assertSee('Bonus')->assertSee('Open a review');
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.range-sets.show', $set))->assertOk()->assertSee('G5')->assertSee('4,000.00');
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.benefits'))->assertOk()->assertSee('Add an allowance or benefit');
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.letters.index'))->assertOk()->assertSee('{increase_pct}', false)->assertSee('discretion');
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.jobs'))->assertOk()->assertSee('Problem solving');

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.wages.store'), ['country' => 'ae', 'currency' => 'usd', 'monthly_amount' => '1500', 'effective_on' => '2027-01-01'])->assertSessionHas('hr_status');
        $this->assertSame('AE', HrMinimumWage::query()->sole()->country);
    }
}
