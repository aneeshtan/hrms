<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Rewards\Bonuses;
use App\Hr\Rewards\MeritMatrix;
use App\Models\AuditLog;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrRewardLetter;
use App\Models\User;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The bonus: eligibility, proration and the multiplier kept to the cent; a second approver; payroll file; reward letters. */
class RewardsBonusAndLettersTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $person;

    private User $other;

    private HrCompany $company;

    private HrGrade $grade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-12-01 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE']);
        $this->grade = HrGrade::factory()->create(['code' => 'G5', 'name' => 'Grade 5', 'bonus_months' => 1.5]);

        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'joined_on' => '2025-01-06']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'joined_on' => '2027-10-01']);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'basic' => '3000.00', 'housing' => '1000.00']);
        EmployeePay::factory()->create(['user_id' => $this->other->id, 'basic' => '3000.00', 'housing' => '1000.00']);
    }

    private function prepare(User $actor, string $payOn = '2027-12-20'): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.rewards.bonus.store'), ['year' => 2027, 'pay_on' => $payOn]);
    }

    public function test_bonus_maths_prorates_joiners_applies_the_multiplier_and_is_not_rounded_to_whole_numbers(): void
    {
        $multipliers = MeritMatrix::DEFAULT_MULTIPLIERS;
        $cutoff = CarbonImmutable::parse('2027-10-01');
        $work = fn (?string $joined, float $base, float $months, ?float $rating, ?string $left = null): array => Bonuses::work(
            $joined === null ? null : CarbonImmutable::parse($joined), $left === null ? null : CarbonImmutable::parse($left), 2027, $cutoff, $base, $months, $rating, $multipliers,
        );

        $joinedMarch = $work('2027-03-01', 3000, 1.5, 4.2);
        $this->assertTrue($joinedMarch['eligible']);
        $this->assertSame(10.0, $joinedMarch['months_served']);
        $this->assertSame(1.25, $joinedMarch['multiplier']);
        $this->assertSame(4687.5, $joinedMarch['amount']);

        $midApril = $work('2027-04-16', 3333, 1.0, 3.5);
        $this->assertSame(8.5, $midApril['months_served']);
        $this->assertSame(2360.88, $midApril['amount']);

        $this->assertSame(5400.0, $work('2025-05-01', 3000, 1.2, 4.7)['amount']);
        $this->assertSame(1500.0, $work('2025-05-01', 3000, 1.0, 2.4)['amount']);
        $this->assertSame(0.0, $work('2025-05-01', 3000, 1.0, 1.9)['amount']);
        $this->assertSame(3000.0, $work('2025-05-01', 3000, 1.0, null)['amount']);
        $this->assertSame(3750.0, $work('2025-05-01', 3000, 1.0, 4.4)['amount']);

        $late = $work('2027-10-01', 3000, 1.0, 4.0);
        $this->assertFalse($late['eligible']);
        $this->assertSame(0.0, $late['amount']);
        $this->assertTrue($work('2027-09-30', 3000, 1.0, 4.0)['eligible']);
        $this->assertFalse($work('2024-01-01', 3000, 1.0, 4.0, '2027-06-30')['eligible']);
        $this->assertFalse($work(null, 3000, 1.0, 4.0)['eligible']);
    }

    public function test_a_bonus_run_is_prepared_by_one_person_approved_by_another_and_downloaded_for_payroll(): void
    {
        $this->prepare($this->hr, '2028-04-01')->assertSessionHas('hr_error');
        $this->prepare($this->hr, '2027-11-30')->assertSessionHas('hr_error');
        $this->prepare($this->person)->assertForbidden();

        app(SettingsStore::class)->set(Bonuses::SETTING, ['basis' => 'basic', 'cutoff' => '10-01', 'multipliers' => [], 'months_override' => [(string) $this->company->id => [(string) $this->grade->id => 2.0]]]);

        $this->prepare($this->hr, '2028-03-31')->assertRedirect();
        $run = HrBonusRun::query()->sole();
        $this->assertSame('2027-10-01', $run->joined_before->toDateString());

        $line = HrBonusLine::query()->where('user_id', $this->person->id)->sole();
        $this->assertTrue($line->eligible);
        $this->assertSame('2.00', $line->bonus_months);
        $this->assertSame('6000.00', $line->amount);
        $this->assertNotSame('6000.00', DB::table('hr_bonus_lines')->where('id', $line->id)->value('amount'));
        $this->assertFalse(HrBonusLine::query()->where('user_id', $this->other->id)->sole()->eligible);

        $this->actingAsStaff($this->hr)->get(route('hr.rewards.bonus.show', $run))->assertOk()->assertSee('6,000.00')->assertSee('Joined on or after 1 Oct 2027');
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.bonus.download', $run))->assertSessionHas('hr_error');

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.bonus.approve', $run))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->post(route('hr.rewards.bonus.approve', $run))->assertForbidden();
        $this->assertFalse($run->refresh()->isApproved());

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.bonus.approve', $run))->assertSessionHas('hr_status');
        $this->assertTrue($run->refresh()->isApproved());
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.bonus.recalculate', $run))->assertSessionHas('hr_error');

        $csv = $this->actingAsStaff($this->hr)->get(route('hr.rewards.bonus.download', $run))->assertOk()->streamedContent();
        $this->assertStringContainsString('Sami Staff', $csv);
        $this->assertStringContainsString('6000.00', $csv);
        $this->assertStringNotContainsString('Omar Other', $csv);
        $this->actingAsStaff($this->person)->get(route('hr.rewards.bonus.download', $run))->assertForbidden();
    }

    public function test_a_refused_bonus_download_returns_to_the_run_and_never_to_the_referer(): void
    {
        $this->prepare($this->hr, '2028-03-31')->assertRedirect();
        $run = HrBonusRun::query()->sole();

        $response = $this->actingAsStaff($this->hr)
            ->withHeader('Referer', 'https://evil.example/sign-in')
            ->get(route('hr.rewards.bonus.download', $run));

        $response->assertRedirect(route('hr.rewards.bonus.show', $run));
        $response->assertSessionHas('hr_error');
    }

    public function test_an_approver_with_a_bonus_in_the_run_or_who_worked_it_out_again_does_not_approve_it(): void
    {
        $thirdHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);
        EmployeeProfile::factory()->create(['user_id' => $this->secondHr->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'joined_on' => '2025-01-06']);
        EmployeePay::factory()->create(['user_id' => $this->secondHr->id, 'basic' => '3000.00', 'housing' => '1000.00']);

        $this->prepare($this->hr)->assertRedirect();
        $run = HrBonusRun::query()->sole();
        $this->assertTrue(HrBonusLine::query()->where('user_id', $this->secondHr->id)->sole()->eligible);

        $this->actingAsStaff($this->secondHr)->get(route('hr.rewards.bonus.show', $run))->assertOk()->assertDontSee('Approve the bonus')->assertSee('Your own bonus is in this run');
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.bonus.approve', $run))->assertSessionHas('hr_error', fn (string $error): bool => str_contains($error, 'Your own bonus is in this run'));
        $this->assertFalse($run->refresh()->isApproved());

        $this->actingAsStaff($thirdHr)->post(route('hr.rewards.bonus.recalculate', $run))->assertSessionHas('hr_status');
        $this->assertSame($thirdHr->id, $run->refresh()->prepared_by);
        $this->actingAsStaff($thirdHr)->post(route('hr.rewards.bonus.approve', $run))->assertSessionHas('hr_error');
        $this->assertFalse($run->refresh()->isApproved());

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.bonus.approve', $run))->assertSessionHas('hr_status');
        $this->assertSame($this->hr->id, $run->refresh()->approved_by);
    }

    public function test_letters_are_issued_by_a_second_person_after_approval_and_never_with_placeholders_left(): void
    {
        $this->prepare($this->hr);
        $run = HrBonusRun::query()->sole();

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.letters.prepare'), ['source' => 'bonus:'.$run->id])->assertSessionHas('hr_error');
        $this->assertSame(0, HrRewardLetter::query()->count());

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.bonus.approve', $run));
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.letters.prepare'), ['source' => 'bonus:'.$run->id])->assertSessionHas('hr_status');

        $letter = HrRewardLetter::query()->sole();
        $this->assertSame($this->person->id, $letter->user_id);
        $this->assertSame('bonus', $letter->kind);
        $this->assertStringContainsString('USD 4,500.00', (string) $letter->body);
        $this->assertStringContainsString('20 December 2027', (string) $letter->body);
        $this->assertStringContainsString('discretion', (string) $letter->body);

        $issue = fn (User $actor): TestResponse => $this->actingAsStaff($actor)->put(route('hr.rewards.letters.update', $letter), ['action' => 'issue']);

        $issue($this->hr)->assertSessionHas('hr_error');
        $issue($this->person)->assertForbidden();

        $this->actingAsStaff($this->hr)->put(route('hr.rewards.letters.update', $letter), ['action' => 'save', 'body' => $letter->body."\n\nYou stay {designation} [check]."])->assertSessionHas('hr_status');
        $issue($this->secondHr)->assertSessionHas('hr_error');
        $this->assertFalse($letter->refresh()->isIssued());

        $this->actingAsStaff($this->hr)->put(route('hr.rewards.letters.update', $letter), ['action' => 'save', 'body' => 'Dear Sami, your bonus is USD 4,500.00.'])->assertSessionHas('hr_status');
        $issue($this->secondHr)->assertSessionHas('hr_status');
        $letter->refresh();
        $this->assertTrue($letter->isIssued());
        $this->assertSame('RW-2027-'.str_pad((string) $letter->id, 5, '0', STR_PAD_LEFT), $letter->reference);

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee($letter->reference)->assertSee('Increment, promotion and bonus letters');
        $this->actingAsStaff($this->person)->get(route('hr.rewards.letters.download', $letter))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAsStaff($this->other)->get(route('hr.rewards.letters.download', $letter))->assertForbidden();
        $this->assertFalse(AuditLog::query()->where('action', 'hr_sensitive_viewed')->where('entity_type', 'user')->where('entity_id', (string) $this->person->id)->exists());
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.letters.download', $letter))->assertOk();
        $this->assertTrue(AuditLog::query()->where('action', 'hr_sensitive_viewed')->where('user_id', $this->hr->id)->where('entity_id', (string) $this->person->id)->exists());
    }

    public function test_letter_templates_are_kept_by_country(): void
    {
        $this->actingAsStaff($this->hr)->put(route('hr.rewards.letters.templates'), ['country' => 'ae', 'parts' => ['bonus' => 'Dear {name}, AED style {bonus}.', 'increment' => '', 'promotion' => '', 'discretionary' => 'At our discretion.']])
            ->assertSessionHas('hr_status');
        $this->actingAsStaff($this->person)->put(route('hr.rewards.letters.templates'), ['country' => 'AE', 'parts' => ['bonus' => 'x']])->assertForbidden();

        $this->prepare($this->hr);
        $run = HrBonusRun::query()->sole();
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.bonus.approve', $run));
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.letters.prepare'), ['source' => 'bonus:'.$run->id]);

        $this->assertSame("Dear Sami Staff, AED style 4,500.00.\n\nAt our discretion.", HrRewardLetter::query()->sole()->body);
        $this->actingAsStaff($this->hr)->get(route('hr.rewards.letters.index', ['country' => 'AE']))->assertOk()->assertSee('AED style');
    }
}
