<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrBenefit;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\HrCompany;
use App\Models\HrCompReview;
use App\Models\HrCompReviewLine;
use App\Models\HrMinimumWage;
use App\Models\HrRewardLetter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Rewards follow the HR scope and the pay rule: group-wide settings belong to HR for the group, runs and reviews can be
 * for one company with its branches, and only HR whose access includes pay sees amounts.
 */
class RewardsScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    private User $groupHr;

    private User $gulfHrNoPay;

    private User $gulfHrPay;

    private User $gulfHrPayToo;

    private User $omanHr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-10 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->inGulf = $this->staffIn($this->gulf, 'Gina Gulf');
        $this->inBranch = $this->staffIn($this->gulfBranch, 'Bilal Branch');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Group HR']);
        $this->gulfHrNoPay = $this->hrFor($this->gulf, false, 'Gulf HR without pay');
        $this->gulfHrPay = $this->hrFor($this->gulf, true, 'Gulf HR with pay');
        $this->gulfHrPayToo = $this->hrFor($this->gulf, true, 'Gulf HR second');
        $this->omanHr = $this->hrFor($this->oman, true, 'Oman HR');
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2024-01-01']);
        EmployeePay::factory()->create(['user_id' => $user->id, 'basic' => '3000.00', 'housing' => '1000.00']);

        return $user;
    }

    private function hrFor(HrCompany $company, bool $seesPay, string $name): User
    {
        $hr = User::factory()->role(Role::HumanResources)->create(['name' => $name]);
        $grant = HrAccessGrant::factory()->holder($hr)->company($company);
        ($seesPay ? $grant->seesPay() : $grant)->create();

        return $hr;
    }

    /** @return array<string, mixed> */
    private function bonusInput(?HrCompany $company): array
    {
        return ['year' => 2026, 'pay_on' => '2026-12-31', 'company_id' => $company?->id];
    }

    /** @return array<string, mixed> */
    private function reviewInput(?HrCompany $company): array
    {
        return [
            'year' => 2026, 'company_id' => $company?->id, 'name' => 'Review 2027', 'effective_on' => '2027-04-01', 'basis' => 'gross',
            'inflation_pct' => '2.5', 'promotion_pct' => '5', 'budget_pct' => '10', 'manager_points' => '2',
        ];
    }

    public function test_group_hr_opens_group_wide_runs_for_everyone_as_before(): void
    {
        $this->actingAsStaff($this->groupHr)->post(route('hr.rewards.bonus.store'), $this->bonusInput(null))->assertRedirect();
        $run = HrBonusRun::query()->sole();
        $this->assertNull($run->company_id);
        $this->assertEqualsCanonicalizing([$this->inGulf->id, $this->inBranch->id, $this->inOman->id], $run->lines()->pluck('user_id')->intersect([$this->inGulf->id, $this->inBranch->id, $this->inOman->id])->values()->all());

        $this->actingAsStaff($this->groupHr)->post(route('hr.rewards.reviews.store'), $this->reviewInput(null))->assertRedirect();
        $review = HrCompReview::query()->sole();
        $this->assertNull($review->company_id);
        $this->assertSame(1, HrCompReviewLine::query()->where('comp_review_id', $review->id)->where('user_id', $this->inOman->id)->count());

        $this->actingAsStaff($this->groupHr)->get(route('hr.rewards.index'))->assertOk()->assertSee('The whole group');
        $this->actingAsStaff($this->groupHr)->get(route('hr.rewards.pay-position'))->assertOk()->assertSee('Gina Gulf')->assertSee('Omar Oman');
    }

    public function test_company_hr_without_pay_is_refused_reward_amounts_but_keeps_job_descriptions(): void
    {
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.rewards.index'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.rewards.pay-position'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.rewards.benefits'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.rewards.letters.index'))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.rewards.bonus.store'), $this->bonusInput($this->gulf))->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.rewards.reviews.store'), $this->reviewInput($this->gulf))->assertForbidden();

        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.rewards.jobs'))->assertOk()->assertSee('Gina Gulf')->assertDontSee('Omar Oman');
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.rewards.jobs.assign'), ['member' => $this->inGulf->id, 'jd_id' => null])->assertRedirect();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.rewards.jobs.assign'), ['member' => $this->inOman->id, 'jd_id' => null])->assertForbidden();
        $this->actingAsStaff($this->gulfHrNoPay)->post(route('hr.rewards.jobs.store'), ['title' => 'Driver'])->assertForbidden();
    }

    public function test_company_hr_with_pay_runs_bonus_and_review_for_their_company_with_its_branches_only(): void
    {
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.bonus.store'), $this->bonusInput(null))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.bonus.store'), $this->bonusInput($this->oman))->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.bonus.store'), $this->bonusInput($this->gulf))->assertRedirect();

        $run = HrBonusRun::query()->sole();
        $this->assertSame($this->gulf->id, (int) $run->company_id);
        $this->assertEqualsCanonicalizing([$this->inGulf->id, $this->inBranch->id], HrBonusLine::query()->where('bonus_run_id', $run->id)->pluck('user_id')->all());

        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.reviews.store'), $this->reviewInput($this->gulf))->assertRedirect();
        $review = HrCompReview::query()->sole();
        $this->assertEqualsCanonicalizing([$this->inGulf->id, $this->inBranch->id], HrCompReviewLine::query()->where('comp_review_id', $review->id)->pluck('user_id')->all());

        $this->actingAsStaff($this->omanHr)->get(route('hr.rewards.bonus.show', $run))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->get(route('hr.rewards.reviews.show', $review))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->post(route('hr.rewards.bonus.approve', $run))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->get(route('hr.rewards.index'))->assertOk()->assertDontSee('Bonus 2026')->assertDontSee('Review 2027');
        $this->actingAsStaff($this->gulfHrNoPay)->get(route('hr.rewards.bonus.show', $run))->assertForbidden();

        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.rewards.pay-position'))->assertOk()
            ->assertSee('Gina Gulf')->assertSee('Bilal Branch')->assertDontSee('Omar Oman');
        $this->actingAsStaff($this->groupHr)->get(route('hr.rewards.bonus.show', $run))->assertOk()->assertSee('Gina Gulf');
    }

    public function test_the_second_person_is_hr_who_looks_after_the_same_company(): void
    {
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.bonus.store'), $this->bonusInput($this->gulf))->assertRedirect();
        $run = HrBonusRun::query()->sole();

        $this->assertSame(1, $this->gulfHrPayToo->notifications()->count());
        $this->assertSame(0, $this->omanHr->notifications()->count());
        $this->assertSame(1, $this->groupHr->notifications()->count(), 'HR for the whole group also looks after the company.');

        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.bonus.approve', $run))->assertRedirect();
        $this->assertSame(HrBonusRun::DRAFT, $run->fresh()->status);
        $this->actingAsStaff($this->gulfHrPayToo)->post(route('hr.rewards.bonus.approve', $run))->assertRedirect();
        $this->assertSame(HrBonusRun::APPROVED, $run->fresh()->status);
    }

    public function test_group_wide_and_country_settings_belong_to_hr_who_covers_them(): void
    {
        $this->actingAsStaff($this->gulfHrPay)->put(route('hr.rewards.bonus.rules'), ['basis' => 'basic', 'cutoff' => '10-01', 'multipliers' => ['1' => 0]])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.range-sets.store'), ['name' => 'Ranges 2028', 'effective_on' => '2028-01-01'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.wages.store'), ['country' => 'OM', 'currency' => 'USD', 'monthly_amount' => '500', 'effective_on' => '2027-01-01'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.wages.store'), ['country' => 'AE', 'currency' => 'USD', 'monthly_amount' => '500', 'effective_on' => '2027-01-01'])->assertRedirect();
        $this->assertSame(['AE'], HrMinimumWage::query()->pluck('country')->all());

        $benefit = ['name' => 'Medical', 'currency' => 'USD', 'frequency' => array_key_first(HrBenefit::FREQUENCIES)];
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.benefits.store'), $benefit)->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.benefits.store'), $benefit + ['country' => 'OM'])->assertForbidden();
        $this->actingAsStaff($this->groupHr)->post(route('hr.rewards.benefits.store'), $benefit + ['is_active' => '1'])->assertRedirect();

        $catalogue = HrBenefit::query()->sole();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.enrolments.store'), ['member' => $this->inOman->id, 'benefit_id' => $catalogue->id, 'starts_on' => '2027-04-01'])->assertForbidden();
        $this->actingAsStaff($this->gulfHrPay)->post(route('hr.rewards.enrolments.store'), ['member' => $this->inGulf->id, 'benefit_id' => $catalogue->id, 'starts_on' => '2027-04-01'])->assertRedirect();
        $this->actingAsStaff($this->omanHr)->get(route('hr.rewards.benefits'))->assertOk()->assertViewHas('enrolments', fn ($rows): bool => $rows->total() === 0);
        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.rewards.benefits'))->assertOk()->assertViewHas('enrolments', fn ($rows): bool => $rows->total() === 1);
    }

    public function test_reward_letters_are_listed_and_issued_only_within_the_pay_scope(): void
    {
        $letter = HrRewardLetter::query()->create(['user_id' => $this->inOman->id, 'kind' => 'bonus', 'body' => 'Dear Omar', 'status' => HrRewardLetter::DRAFT, 'prepared_by' => $this->groupHr->id]);

        $this->actingAsStaff($this->gulfHrPay)->get(route('hr.rewards.letters.index'))->assertOk()->assertDontSee('Omar Oman');
        $this->actingAsStaff($this->omanHr)->get(route('hr.rewards.letters.index'))->assertOk()->assertSee('Omar Oman');
        $this->actingAsStaff($this->gulfHrPay)->put(route('hr.rewards.letters.update', $letter), ['action' => 'save', 'body' => 'Changed'])->assertForbidden();
        $this->assertSame('Dear Omar', $letter->fresh()->body);
    }
}
