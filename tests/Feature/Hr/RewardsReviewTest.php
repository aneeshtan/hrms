<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDenied;
use App\Hr\Org\Pay;
use App\Hr\Rewards\CompReviews;
use App\Hr\Rewards\MeritMatrix;
use App\Models\AuditLog;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCompReview;
use App\Models\HrCompReviewLine;
use App\Models\HrGrade;
use App\Models\HrRating;
use App\Models\HrRewardLetter;
use App\Models\HrSalaryRange;
use App\Models\HrSalaryRangeSet;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The compensation review: merit matrix, the increase maths, managers within the guideline, the CSV round trip and finalising. */
class RewardsReviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $manager;

    private User $person;

    private User $other;

    private HrGrade $grade;

    private HrGrade $higherGrade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        $company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE']);
        $this->grade = HrGrade::factory()->create(['code' => 'G5', 'name' => 'Grade 5', 'sort_order' => 5]);
        $this->higherGrade = HrGrade::factory()->create(['code' => 'G6', 'name' => 'Grade 6', 'sort_order' => 6]);

        $set = HrSalaryRangeSet::factory()->approved()->create(['effective_on' => '2027-01-01']);
        HrSalaryRange::factory()->create(['range_set_id' => $set->id, 'grade_id' => $this->grade->id, 'min_monthly' => '3000.00', 'mid_monthly' => '4000.00', 'max_monthly' => '5000.00']);

        foreach ([$this->person, $this->other, $this->hr, $this->secondHr] as $member) {
            EmployeeProfile::factory()->create(['user_id' => $member->id, 'company_id' => $company->id, 'grade_id' => $this->grade->id, 'joined_on' => '2025-01-06', 'designation' => 'Sales executive']);
            EmployeePay::factory()->create(['user_id' => $member->id, 'basic' => '3000.00', 'housing' => '1000.00']);
        }
    }

    /** @param  array<string, mixed>  $rules */
    private function open(array $rules = []): HrCompReview
    {
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.reviews.store'), [
            'year' => 2027,
            'name' => 'Review 2027',
            'effective_on' => '2027-04-01',
            'basis' => 'gross',
            'inflation_pct' => '2.5',
            'promotion_pct' => '5',
            'budget_pct' => '10',
            'manager_points' => '2',
            ...$rules,
        ])->assertRedirect();

        return HrCompReview::query()->latest('id')->firstOrFail();
    }

    private function lineOf(HrCompReview $review, User $member): HrCompReviewLine
    {
        return HrCompReviewLine::query()->where('comp_review_id', $review->id)->where('user_id', $member->id)->firstOrFail();
    }

    /** @param  array<string, mixed>  $input */
    private function calibrate(User $actor, HrCompReviewLine $line, array $input): TestResponse
    {
        return $this->actingAsStaff($actor)->put(route('hr.rewards.review-lines.calibrate', $line), $input);
    }

    public function test_the_merit_matrix_is_looked_up_by_rating_band_and_compa_ratio_band(): void
    {
        $matrix = MeritMatrix::DEFAULT;

        $this->assertSame(0.0, MeritMatrix::merit($matrix, 1.9, 0.8));
        $this->assertSame(2.0, MeritMatrix::merit($matrix, 2.0, 0.89));
        $this->assertSame(3.0, MeritMatrix::merit($matrix, 3.4, 0.9));
        $this->assertSame(3.0, MeritMatrix::merit($matrix, 3.0, 1.1));
        $this->assertSame(2.0, MeritMatrix::merit($matrix, 3.0, 1.11));
        $this->assertSame(4.0, MeritMatrix::merit($matrix, 3.5, null));
        $this->assertSame(8.0, MeritMatrix::merit($matrix, 4.5, 0.85));
        $this->assertSame(5.0, MeritMatrix::merit($matrix, 5.0, 1.2));
        $this->assertSame(0.0, MeritMatrix::merit($matrix, null, 0.8));

        $edited = MeritMatrix::clean(['r4' => ['mid' => '4.75', 'low' => 'x'], 'r6' => ['high' => 80]]);
        $this->assertSame(4.75, MeritMatrix::merit($edited, 3.6, 1.0));
        $this->assertSame(5.0, MeritMatrix::merit($edited, 3.6, 0.5));
        $this->assertSame(50.0, MeritMatrix::merit($edited, 4.9, 1.5));
    }

    public function test_the_proposed_increase_adds_every_part_and_applies_it_to_gross_or_basic_pay(): void
    {
        Notification::fake();
        $review = $this->open();
        $line = $this->lineOf($review, $this->person);

        $this->assertSame('1.000', $line->compa_ratio);
        $this->assertSame('2.50', $line->inflation_pct);
        $this->assertSame('0.00', $line->merit_pct);
        $this->assertSame(4, HrCompReviewLine::query()->where('comp_review_id', $review->id)->count());
        Notification::assertSentTo($this->manager, HrNotice::class, fn (HrNotice $notice): bool => $notice->kind === HrNotice::COMP_REVIEW_OPEN && str_contains($notice->url, '/team'));
        Notification::assertNotSentTo($this->other, HrNotice::class);

        $this->calibrate($this->hr, $line, ['rating' => '3.6', 'correction_pct' => '1', 'promoted' => '1', 'new_grade_id' => $this->higherGrade->id])->assertSessionHas('hr_status');
        $line->refresh();

        $this->assertSame('4.00', $line->merit_pct);
        $this->assertSame('5.00', $line->promotion_pct);
        $this->assertSame(12.5, $line->totalPct());
        $this->assertSame('500.00', $line->increase_amount);
        $this->assertSame(['basic' => 3375.0, 'housing' => 1125.0, 'transport' => 0.0, 'other' => 0.0], $line->parts('new'));
        $this->assertSame(4500.0, $line->gross('new'));

        $budget = app(CompReviews::class)->budget($review->refresh(), $review->lines()->get());
        $this->assertSame(16000.0, $budget['USD']['payroll']);
        $this->assertSame(1600.0, $budget['USD']['pool']);
        $this->assertSame(800.0, $budget['USD']['spend']);

        $this->actingAsStaff($this->hr)->put(route('hr.rewards.reviews.update', $review), [
            'name' => 'Review 2027', 'effective_on' => '2027-04-01', 'basis' => 'basic', 'inflation_pct' => '2.5', 'promotion_pct' => '5',
            'budget_pct' => '10', 'manager_points' => '2', 'inflation_by_country' => [['country' => 'ae', 'pct' => '3.5']],
        ])->assertSessionHas('hr_status');
        $line->refresh();

        $this->assertSame('3.50', $line->inflation_pct);
        $this->assertSame(13.5, $line->totalPct());
        $this->assertSame('405.00', $line->increase_amount);
        $this->assertSame(['basic' => 3405.0, 'housing' => 1000.0, 'transport' => 0.0, 'other' => 0.0], $line->parts('new'));

        $this->assertSame([0.05, ['basic' => 0.07, 'housing' => 0.08]], CompReviews::raise(['basic' => 0.05, 'housing' => 0.05], 50.0, 'gross'));
        [$increase, $new] = CompReviews::raise(['basic' => 1000.05, 'housing' => 500.05], 3.0, 'gross');
        $this->assertSame(45.0, $increase);
        $this->assertSame(1545.1, round(array_sum($new), 2));
    }

    public function test_a_manager_adjusts_only_their_direct_reports_within_the_guideline_with_a_reason(): void
    {
        $review = $this->open();
        $line = $this->lineOf($review, $this->person);
        $otherLine = $this->lineOf($review, $this->other);

        $this->actingAsStaff($this->manager)->get(route('hr.rewards.reviews.team', $review))->assertOk()
            ->assertSee('Sami Staff')->assertDontSee('Omar Other')->assertDontSee('IBAN');
        $this->assertSame(1, AuditLog::query()->where('action', Pay::VIEWED)->where('user_id', $this->manager->id)->count());
        $this->actingAsStaff($this->manager)->get(route('hr.rewards.reviews.show', $review))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('hr.rewards.reviews.team', $review))->assertForbidden();

        $adjust = fn (User $actor, HrCompReviewLine $target, array $input): TestResponse => $this->actingAsStaff($actor)->put(route('hr.rewards.review-lines.adjust', $target), $input);

        $adjust($this->manager, $line, ['points' => '2.5', 'reason' => 'Star performer'])->assertSessionHas('hr_error');
        $adjust($this->manager, $line, ['points' => '1.5'])->assertSessionHas('hr_error');
        $adjust($this->manager, $otherLine, ['points' => '1', 'reason' => 'Not mine'])->assertForbidden();
        $adjust($this->person, $line, ['points' => '2', 'reason' => 'Myself'])->assertForbidden();
        $this->assertSame('0.00', $line->refresh()->manager_adjust_pct);

        $adjust($this->manager, $line, ['points' => '-1.5', 'reason' => 'Missed targets twice'])->assertSessionHas('hr_status');
        $line->refresh();
        $this->assertSame('-1.50', $line->manager_adjust_pct);
        $this->assertSame('Missed targets twice', $line->manager_reason);
        $this->assertSame(1.0, $line->totalPct());
        $this->assertSame('40.00', $line->increase_amount);
        $this->assertNotSame('Missed targets twice', DB::table('hr_comp_review_lines')->where('id', $line->id)->value('manager_reason'));

        $this->calibrate($this->hr, $line, ['hr_adjust_pct' => '1'])->assertSessionHas('hr_error');
        $this->calibrate($this->hr, $this->lineOf($review, $this->hr), ['correction_pct' => '5'])->assertSessionHas('hr_error');
        $this->calibrate($this->manager, $line, ['correction_pct' => '5'])->assertForbidden();
    }

    public function test_the_review_goes_to_excel_and_back_with_a_check_before_saving(): void
    {
        $review = $this->open();

        $download = $this->actingAsStaff($this->hr)->get(route('hr.rewards.reviews.download', $review))->assertOk();
        $csv = $download->streamedContent();
        $this->assertStringContainsString('email,name,currency,current_gross,rating', $csv);
        $this->assertStringContainsString($this->person->email, $csv);
        $this->actingAsStaff($this->person)->get(route('hr.rewards.reviews.download', $review))->assertForbidden();

        $edited = "email,name,rating,correction_pct,promoted,new_grade,hr_adjust_pct,hr_reason,new_gross\n"
            .$this->person->email.",Sami Staff,4.6,2,no,,0,,99999\n"
            ."nobody@example.com,Ghost,3,0,no,,0,,\n"
            .$this->other->email.",Omar Other,7,0,maybe,G9,1,,\n"
            .$this->hr->email.",Hana HR,3,0,no,,0,,\n";

        $response = $this->actingAsStaff($this->hr)->post(route('hr.rewards.reviews.check', $review), ['file' => UploadedFile::fake()->createWithContent('review.csv', $edited)])->assertOk()
            ->assertSee('Nobody with this email is in the review')->assertSee('Write yes or no')->assertSee('No grade has this code')->assertSee('This is your own line');
        $checked = $response->viewData('checked');
        $this->assertCount(1, $checked['changes']);
        $this->assertSame(['rating', 'correction_pct'], $checked['changes'][0]['columns']);
        $this->assertSame('0.00', $this->lineOf($review, $this->person)->correction_pct);

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.reviews.apply', $review), ['token' => $response->viewData('token')])->assertSessionHas('hr_status');
        $line = $this->lineOf($review, $this->person);
        $this->assertSame('2.00', $line->correction_pct);
        $this->assertSame('4.6', $line->rating);
        $this->assertSame('6.50', $line->merit_pct);
        $this->assertSame(11.0, $line->totalPct());
        $this->assertSame('440.00', $line->increase_amount);
        $this->assertNull($this->lineOf($review, $this->other)->rating);
    }

    public function test_finalising_needs_a_second_person_and_turns_each_increase_into_a_pay_change_from_the_review_date(): void
    {
        $review = $this->open();
        $line = $this->lineOf($review, $this->person);
        $this->calibrate($this->hr, $line, ['rating' => '3.6', 'correction_pct' => '1', 'promoted' => '1', 'new_grade_id' => $this->higherGrade->id]);

        $this->actingAsStaff($this->hr)->get(route('hr.rewards.reviews.show', $review))->assertOk()
            ->assertSee('Sami Staff')->assertSee('12.5%')->assertSee('4,500.00')->assertSee('You opened or last changed this review')->assertDontSee('Finalise the review');
        $this->actingAsStaff($this->secondHr)->get(route('hr.rewards.reviews.show', $review))->assertOk()->assertSee('Finalise the review');
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.reviews.finalise', $review))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->manager)->post(route('hr.rewards.reviews.finalise', $review))->assertForbidden();
        $this->assertTrue($review->refresh()->isOpen());

        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.reviews.finalise', $review))->assertSessionHas('hr_status');
        $review->refresh();
        $this->assertTrue($review->isFinalised());
        $this->assertSame($this->secondHr->id, $review->finalised_by);

        $movement = EmployeeMovement::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame('promotion', $movement->kind);
        $this->assertSame('2027-04-01', $movement->effective_on->toDateString());
        $this->assertSame($this->hr->id, $movement->created_by);
        $this->assertSame($this->secondHr->id, $movement->decided_by);
        $this->assertSame(EmployeeMovement::APPLIED, $movement->status);

        $pay = app(Pay::class)->current($this->person);
        $this->assertSame('2027-04-01', $pay->effective_on->toDateString());
        $this->assertSame('3375.00', $pay->basic);
        $this->assertSame(4500.0, $pay->gross());
        $this->assertSame($this->higherGrade->id, EmployeeProfile::query()->where('user_id', $this->person->id)->value('grade_id'));

        foreach ([$this->hr, $this->secondHr] as $own) {
            $this->assertSame(EmployeeMovement::PENDING, EmployeeMovement::query()->where('user_id', $own->id)->sole()->status);
        }

        $this->actingAsStaff($this->manager)->put(route('hr.rewards.review-lines.adjust', $line), ['points' => '1', 'reason' => 'Late'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->manager)->get(route('hr.rewards.reviews.team', $review))->assertOk()->assertSee('proposals no longer change');
        $this->calibrate($this->secondHr, $line, ['correction_pct' => '3'])->assertSessionHas('hr_error');

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.letters.prepare'), ['source' => 'review:'.$review->id])->assertSessionHas('hr_status');
        $letter = HrRewardLetter::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame('promotion', $letter->kind);
        $this->assertStringContainsString('12.5%', (string) $letter->body);
        $this->assertStringContainsString('USD 4,000.00 to USD 4,500.00', (string) $letter->body);
        $this->assertStringContainsString('1 April 2027', (string) $letter->body);
        $this->assertStringContainsString('G6 (Grade 6)', (string) $letter->body);
    }

    public function test_whoever_changes_hr_figures_in_a_review_becomes_its_preparer_and_cannot_finalise_it(): void
    {
        $review = $this->open();
        $rules = ['name' => 'Review 2027', 'effective_on' => '2027-04-01', 'basis' => 'gross', 'inflation_pct' => '9', 'promotion_pct' => '5', 'budget_pct' => '10', 'manager_points' => '2'];

        $this->actingAsStaff($this->secondHr)->put(route('hr.rewards.reviews.update', $review), $rules)->assertSessionHas('hr_status');
        $this->assertSame($this->secondHr->id, $review->refresh()->prepared_by);
        $this->actingAsStaff($this->secondHr)->get(route('hr.rewards.reviews.show', $review))->assertOk()->assertDontSee('Finalise the review');
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.reviews.finalise', $review))->assertSessionHas('hr_error');
        $this->assertTrue($review->refresh()->isOpen());

        $this->calibrate($this->hr, $this->lineOf($review, $this->person), ['correction_pct' => '3'])->assertSessionHas('hr_status');
        $this->assertSame($this->hr->id, $review->refresh()->prepared_by);
        $this->actingAsStaff($this->hr)->post(route('hr.rewards.reviews.finalise', $review))->assertSessionHas('hr_error');

        $edited = "email,correction_pct\n".$this->other->email.",4\n";
        $token = $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.reviews.check', $review), ['file' => UploadedFile::fake()->createWithContent('review.csv', $edited)])->assertOk()->viewData('token');
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.reviews.apply', $review), ['token' => $token])->assertSessionHas('hr_status');
        $this->assertSame($this->secondHr->id, $review->refresh()->prepared_by);
        $this->actingAsStaff($this->secondHr)->post(route('hr.rewards.reviews.finalise', $review))->assertSessionHas('hr_error');

        $this->actingAsStaff($this->manager)->put(route('hr.rewards.review-lines.adjust', $this->lineOf($review, $this->person)), ['points' => '1', 'reason' => 'Strong year'])->assertSessionHas('hr_status');
        $this->assertSame($this->secondHr->id, $review->refresh()->prepared_by);

        $this->actingAsStaff($this->hr)->post(route('hr.rewards.reviews.finalise', $review))->assertSessionHas('hr_status');
        $this->assertTrue($review->refresh()->isFinalised());
    }

    public function test_finalising_leaves_out_a_line_whose_pay_changed_since_the_review_opened_and_runs_once(): void
    {
        $review = $this->open();
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'effective_on' => '2027-03-01', 'basic' => '3600.00', 'housing' => '1000.00']);
        $stale = HrCompReview::query()->findOrFail($review->id);

        $result = app(CompReviews::class)->finalise($review, $this->secondHr);

        $this->assertCount(1, $result['skipped']);
        $this->assertStringContainsString('Sami Staff: pay changed since the review opened', $result['skipped'][0]);
        $this->assertFalse(EmployeeMovement::query()->where('user_id', $this->person->id)->exists());
        $this->assertSame('3600.00', app(Pay::class)->current($this->person)->basic);
        $this->assertSame(EmployeeMovement::APPLIED, EmployeeMovement::query()->where('user_id', $this->other->id)->sole()->status);
        $movements = EmployeeMovement::query()->count();

        try {
            app(CompReviews::class)->finalise($stale, $this->secondHr);
            $this->fail('A review finalised twice.');
        } catch (LeaveDenied $denied) {
            $this->assertStringContainsString('finalised', $denied->getMessage());
        }

        $this->assertSame($movements, EmployeeMovement::query()->count());
    }

    public function test_ratings_come_from_the_performance_module_when_it_is_installed(): void
    {
        if (! Schema::hasTable('hr_ratings') || ! class_exists('App\\Hr\\Performance\\Ratings') || ! class_exists('App\\Models\\HrRating')) {
            $this->markTestSkipped('The Performance module (hr_ratings and App\\Hr\\Performance\\Ratings) is not installed in this build.');
        }

        HrRating::factory()->create(['user_id' => $this->person->id, 'year' => 2027, 'rating' => 4.6]);
        $review = $this->open();

        $line = $this->lineOf($review, $this->person);
        $this->assertSame('4.6', $line->rating);
        $this->assertSame('6.50', $line->merit_pct);
        $this->assertNull($this->lineOf($review, $this->other)->rating);
    }
}
