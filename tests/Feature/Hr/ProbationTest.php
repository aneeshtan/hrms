<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Probation\ProbationRules;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrProbationReview;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Probation decisions: the manager recommends confirm, extend or do not confirm; HR other than the recommender
 * approves; confirm and extend reach the file and the person; do not confirm hands HR to the exit; extensions stay
 * within the company's longest probation; everything within each viewer's reach.
 */
class ProbationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $omanHr;

    private User $manager;

    private User $person;

    private User $noManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Omar Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->country('OM')->create();
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);

        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id, 'joined_on' => '2026-08-15', 'probation_ends_on' => '2027-02-14']);
        $this->noManager = User::factory()->role(Role::Employee)->create(['name' => 'Nadia Nobody']);
        EmployeeProfile::factory()->create(['user_id' => $this->noManager->id, 'company_id' => $this->gulf->id, 'joined_on' => '2026-09-01', 'probation_ends_on' => '2027-02-28']);
    }

    public function test_the_daily_warning_opens_a_review_the_manager_recommends_and_hr_confirms(): void
    {
        $this->artisan('hr:alerts')->assertSuccessful();
        $review = HrProbationReview::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(HrProbationReview::WAITING_MANAGER, $review->status);
        $this->assertSame(route('hr.movements.probation.show', $review), $this->manager->notifications()->sole()->data['url']);

        // The person never sees the review; their manager and HR do.
        $this->actingAsStaff($this->person)->get(route('hr.movements.probation.show', $review))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->get(route('hr.movements.probation.show', $review))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.movements.probation.show', $review))->assertOk()->assertSee('Your recommendation')->assertDontSee('Approve:');

        $this->actingAsStaff($this->manager)->post(route('hr.movements.probation.recommend', $review), ['recommendation' => 'confirm'])->assertSessionHas('hr_status');
        $this->assertSame([HrProbationReview::WAITING_HR, $this->manager->id], [$review->fresh()->status, $review->fresh()->recommended_by]);
        $this->assertSame(1, $this->gulfHr->notifications()->where('data->kind', HrNotice::PROBATION_RECOMMENDED)->count());
        $this->assertSame(0, $this->omanHr->notifications()->where('data->kind', HrNotice::PROBATION_RECOMMENDED)->count());

        // Only HR approves; the manager cannot.
        $this->actingAsStaff($this->manager)->post(route('hr.movements.probation.approve', $review))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.approve', $review), ['note' => 'Well done'])->assertSessionHas('hr_status');

        $profile = $this->person->employeeProfile()->first();
        $this->assertSame(['confirmed', '2027-02-02'], [$profile->probation_outcome, $profile->probation_confirmed_on->toDateString()]);
        $this->assertSame(HrProbationReview::DECIDED, $review->fresh()->status);
        $this->assertSame('Your probation is confirmed', $this->person->notifications()->sole()->data['title']);
        $this->assertSame(1, $this->manager->notifications()->where('data->kind', HrNotice::PROBATION_DECIDED)->count());
        foreach (['hr_probation_recommended', 'hr_probation_approved', 'employee_file_saved'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action]);
        }

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Confirmed on 2 Feb 2027');
    }

    public function test_an_extension_needs_a_reason_and_stays_within_the_longest_probation_then_starts_again(): void
    {
        $this->actingAsStaff($this->groupHr)->post(route('hr.movements.probation.start', $this->person))->assertSessionHas('hr_status');
        $review = HrProbationReview::query()->sole();
        $recommend = fn (array $input) => $this->actingAsStaff($this->manager)->post(route('hr.movements.probation.recommend', $review), $input);

        $recommend(['recommendation' => 'extend', 'extend_to' => '2027-02-10', 'reason' => 'More time'])->assertSessionHas('hr_error', 'Extend the probation to a day after 14 Feb 2027.');
        $recommend(['recommendation' => 'extend', 'extend_to' => '2027-03-10'])->assertSessionHas('hr_error', 'Give the reason for extending the probation.');
        $recommend(['recommendation' => 'extend', 'reason' => 'x'])->assertSessionHasErrors('extend_to');
        // Joined 15 Aug 2026; six months is the most, so 15 Feb 2027.
        $recommend(['recommendation' => 'extend', 'extend_to' => '2027-03-10', 'reason' => 'More time'])
            ->assertSessionHas('hr_error', 'A probation in SAMPLE Gulf runs at most until 15 Feb 2027, counted from the joining date.');

        // HR of the company allows nine months there; a branch takes its company's figure.
        $this->actingAsStaff($this->omanHr)->put(route('hr.movements.probation.rules'), ['company_id' => $this->gulf->id, 'months' => 9])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.movements.probation.rules'), ['company_id' => $this->gulf->id, 'months' => 13])->assertSessionHasErrors('months');
        $this->actingAsStaff($this->gulfHr)->put(route('hr.movements.probation.rules'), ['company_id' => $this->gulf->id, 'months' => 9])->assertSessionHas('hr_status');
        $branch = HrCompany::factory()->branchOf($this->gulf)->create();
        $this->assertSame([9, 9, 6], [app(ProbationRules::class)->maxMonths($this->gulf->id), app(ProbationRules::class)->maxMonths($branch->id), app(ProbationRules::class)->maxMonths($this->oman->id)]);

        $recommend(['recommendation' => 'extend', 'extend_to' => '2027-03-10', 'reason' => 'More time'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.approve', $review))->assertSessionHas('hr_status');

        $profile = $this->person->employeeProfile()->first();
        $this->assertSame(['extended', '2027-03-10', null], [$profile->probation_outcome, $profile->probation_ends_on->toDateString(), $profile->probation_alerted_on]);
        $this->assertSame('Your probation is extended to 10 Mar 2027', $this->person->notifications()->sole()->data['title']);

        // As the new date nears, a new round opens.
        $this->travelTo(CarbonImmutable::parse('2027-03-01 06:00:00', 'UTC'));
        $this->artisan('hr:alerts')->assertSuccessful();
        $this->assertSame(2, HrProbationReview::query()->where('user_id', $this->person->id)->count());
        $this->assertSame('2027-03-10', HrProbationReview::query()->where('status', HrProbationReview::WAITING_MANAGER)->where('user_id', $this->person->id)->sole()->ends_on->toDateString());
    }

    public function test_hr_who_recommended_does_not_approve_and_a_recommendation_can_be_sent_back(): void
    {
        // With no manager, HR recommends.
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.start', $this->noManager))->assertSessionHas('hr_status', 'The review is open. Recommend below.');
        $review = HrProbationReview::query()->sole();
        $this->actingAsStaff($this->manager)->post(route('hr.movements.probation.recommend', $review), ['recommendation' => 'confirm'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.recommend', $review), ['recommendation' => 'confirm'])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.approve', $review))
            ->assertSessionHas('hr_error', 'You recommended this, so someone else in HR approves it.');
        $this->actingAsStaff($this->omanHr)->post(route('hr.movements.probation.approve', $review))->assertForbidden();
        $this->assertSame(HrProbationReview::WAITING_HR, $review->fresh()->status);

        $this->actingAsStaff($this->groupHr)->post(route('hr.movements.probation.send-back', $review), [])->assertSessionHasErrors('note');
        $this->actingAsStaff($this->groupHr)->post(route('hr.movements.probation.send-back', $review), ['note' => 'Talk to the team lead first'])->assertSessionHas('hr_status');
        $this->assertSame([HrProbationReview::WAITING_MANAGER, null], [$review->fresh()->status, $review->fresh()->recommendation]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_probation_sent_back']);

        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.recommend', $review), ['recommendation' => 'confirm'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.movements.probation.approve', $review))->assertSessionHas('hr_status');
        $this->assertSame('confirmed', $this->noManager->employeeProfile()->value('probation_outcome'));
    }

    public function test_do_not_confirm_leads_hr_to_the_exit_and_tells_nobody(): void
    {
        $this->actingAsStaff($this->groupHr)->post(route('hr.movements.probation.start', $this->person));
        $review = HrProbationReview::query()->sole();

        $this->actingAsStaff($this->manager)->post(route('hr.movements.probation.recommend', $review), ['recommendation' => 'end'])->assertSessionHas('hr_error', 'Give the reason for not confirming the probation.');
        $this->actingAsStaff($this->manager)->post(route('hr.movements.probation.recommend', $review), ['recommendation' => 'end', 'reason' => 'Targets missed three months running'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.approve', $review))
            ->assertRedirect(route('hr.exits.index', ['member' => $this->person->id, 'kind' => 'probation_failure']).'#terminate');

        $this->assertSame([null, '2027-02-14'], [$this->person->employeeProfile()->value('probation_outcome'), $this->person->employeeProfile()->first()->probation_ends_on->toDateString()]);
        $this->assertSame(0, $this->person->notifications()->count());
        $this->actingAsStaff($this->gulfHr)->get(route('hr.exits.index', ['member' => $this->person->id, 'kind' => 'probation_failure']))->assertOk()
            ->assertSee('value="'.$this->person->id.'" selected', false)->assertSee('value="probation_failure" selected', false);
    }

    public function test_hr_lists_the_probations_ending_soon_and_overdue_within_their_reach(): void
    {
        $late = User::factory()->role(Role::Employee)->create(['name' => 'Laila Late']);
        EmployeeProfile::factory()->create(['user_id' => $late->id, 'company_id' => $this->gulf->id, 'probation_ends_on' => '2027-01-20']);
        $far = User::factory()->role(Role::Employee)->create(['name' => 'Fadi Far']);
        EmployeeProfile::factory()->create(['user_id' => $far->id, 'company_id' => $this->gulf->id, 'probation_ends_on' => '2027-06-01']);
        $inOman = User::factory()->role(Role::Employee)->create(['name' => 'Rami Oman']);
        EmployeeProfile::factory()->create(['user_id' => $inOman->id, 'company_id' => $this->oman->id, 'probation_ends_on' => '2027-02-10']);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.movements.probation.index'))->assertOk()
            ->assertSeeInOrder(['Laila Late', 'Overdue 13 days', 'Sami Staff', 'Nadia Nobody'])
            ->assertDontSee('Fadi Far')->assertDontSee('Rami Oman');
        $this->actingAsStaff($this->manager)->get(route('hr.movements.probation.index'))->assertForbidden();
        $this->actingAsStaff($this->omanHr)->post(route('hr.movements.probation.start', $this->person))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.movements.probation.start', $far))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.movements.index'))->assertOk()->assertSee(route('hr.movements.probation.index'));
    }
}
