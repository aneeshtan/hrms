<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Movements\Movements;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrOffer;
use App\Models\HrRequisition;
use App\Models\HrSalaryRange;
use App\Models\HrSalaryRangeSet;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Hiring review fixes: headcount, offer approval against the range, the requisition's two steps and internal hires. */
class HiringReviewFixesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $hr2;

    private User $manager;

    private HrCompany $company;

    private HrGrade $grade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->hr2 = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Trading LLC', 'country' => 'AE', 'currency' => 'EUR']);
        $this->grade = HrGrade::factory()->create(['code' => 'F', 'name' => 'Grade F', 'notice_months' => 2]);
    }

    public function test_a_requisition_takes_no_offers_or_hires_past_its_headcount(): void
    {
        $requisition = $this->requisition(['headcount' => 1]);
        $first = $this->application($requisition, 'first@example.test');
        $second = $this->application($requisition, 'second@example.test');
        $this->acceptedOffer($first);
        $this->acceptedOffer($second);

        $this->onboard($first, ['role' => Role::Employee->value])->assertSessionHas('hr_status');
        $this->assertSame(HrRequisition::CLOSED, $requisition->fresh()->status);

        $refusal = 'The requisition "Sales executive" is closed, so it takes no more offers or hires.';
        $this->onboard($second, ['role' => Role::Employee->value])->assertSessionHas('hr_error', $refusal);
        $this->assertNull($second->fresh()->hired_user_id);
        $this->assertSame(0, User::query()->where('email', 'second@example.test')->count());

        $third = $this->application($requisition, 'third@example.test', 'interview');
        $this->prepareOffer($third, ['basic' => 1000])->assertSessionHas('hr_error', $refusal);
        $this->assertSame(0, HrOffer::query()->where('application_id', $third->id)->count());
    }

    public function test_an_open_requisition_whose_headcount_is_filled_refuses_offers(): void
    {
        $requisition = $this->requisition(['headcount' => 1]);
        HrApplication::factory()->create(['requisition_id' => $requisition->id, 'stage' => 'hired']);
        $waiting = $this->application($requisition, 'waiting@example.test');
        $approved = $this->offer($waiting, HrOffer::APPROVED);
        $refusal = 'The requisition "Sales executive" has filled its headcount of 1, so it takes no more offers or hires.';

        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $approved), ['action' => 'send', 'body' => 'Welcome.'])->assertSessionHas('hr_error', $refusal);
        $this->assertSame(HrOffer::APPROVED, $approved->fresh()->status);

        $approved->update(['status' => HrOffer::DRAFT, 'prepared_by' => $this->hr2->id]);
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $approved), ['action' => 'approve'])->assertSessionHas('hr_error', $refusal);
        $this->assertSame(HrOffer::DRAFT, $approved->fresh()->status);

        $approved->update(['status' => HrOffer::WITHDRAWN]);
        $this->prepareOffer($waiting, ['basic' => 1000])->assertSessionHas('hr_error', $refusal);
    }

    public function test_an_offer_that_cannot_be_checked_against_a_range_needs_a_second_person(): void
    {
        $requisition = $this->requisition(['headcount' => 5]);
        $approve = fn (User $user, HrOffer $offer) => $this->actingAsStaff($user)->put(route('hr.hiring.offers.update', $offer), ['action' => 'approve']);
        $second = ', so someone else in HR, or an administrator, approves it.';

        $noGrade = $this->application($requisition, 'a@example.test', 'interview');
        $this->prepareOffer($noGrade, ['grade_id' => '', 'basic' => 99000])->assertSessionHas('hr_status');
        $offer = HrOffer::query()->where('application_id', $noGrade->id)->sole();
        $approve($this->hr, $offer)->assertSessionHas('hr_error', 'This offer has no grade to check the salary range against'.$second);
        $this->assertSame(HrOffer::DRAFT, $offer->fresh()->status);
        $approve($this->hr2, $offer)->assertSessionHas('hr_status');
        $this->assertSame(HrOffer::APPROVED, $offer->fresh()->status);

        $noRange = $this->application($requisition, 'b@example.test', 'interview');
        $this->prepareOffer($noRange, ['basic' => 99000])->assertSessionHas('hr_status');
        $offer = HrOffer::query()->where('application_id', $noRange->id)->sole();
        $approve($this->hr, $offer)->assertSessionHas('hr_error', 'There is no approved salary range for this offer\'s grade'.$second);

        $set = HrSalaryRangeSet::factory()->approved()->create(['effective_on' => '2027-01-01']);
        $usd = HrSalaryRange::factory()->create(['range_set_id' => $set->id, 'grade_id' => $this->grade->id, 'currency' => 'USD']);
        $approve($this->hr, $offer)->assertSessionHas('hr_error', 'The salary range is in USD, not EUR, so this offer could not be checked against it'.$second);
        $this->assertSame(HrOffer::DRAFT, $offer->fresh()->status);

        $usd->update(['currency' => 'EUR']);
        $approve($this->hr, $offer)->assertSessionHas('hr_error', 'This offer is above the salary range'.$second);

        $inside = $this->application($requisition, 'c@example.test', 'interview');
        $this->prepareOffer($inside, ['basic' => 4000])->assertSessionHas('hr_status', 'The offer is prepared. Approve it, then issue the letter.');
        $offer = HrOffer::query()->where('application_id', $inside->id)->sole();
        $this->assertSame('inside', $offer->range_check);

        // A lower range approved after the offer was prepared is what counts when it is approved.
        $usd->update(['max_monthly' => '3500.00', 'mid_monthly' => '3200.00']);
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $inside))->assertOk()->assertSee('This offer is above the salary range'.$second);
        $approve($this->hr, $offer)->assertSessionHas('hr_error', 'This offer is above the salary range'.$second);
        $approve($this->hr2, $offer)->assertSessionHas('hr_status');
        $this->assertSame('above', $offer->fresh()->range_check);
    }

    public function test_the_manager_who_approved_the_first_step_does_not_approve_the_hr_step(): void
    {
        $requester = User::factory()->role(Role::Manager)->reportsTo($this->hr)->create(['name' => 'Rana Requester']);
        $requisition = HrRequisition::factory()->create([
            'title' => 'Sales executive', 'requested_by' => $requester->id, 'hiring_manager_id' => $requester->id,
            'status' => HrRequisition::WAITING, 'approval_step' => HrRequisition::STEP_MANAGER, 'manager_approver_id' => $this->hr->id, 'submitted_at' => now(),
        ]);
        $decide = fn (User $user) => $this->actingAsStaff($user)->put(route('hr.hiring.requisitions.decide', $requisition), ['action' => 'approve']);

        $decide($this->hr)->assertSessionHas('hr_status', 'Approved. It now goes to HR.');
        $this->assertSame(HrRequisition::STEP_HR, $requisition->fresh()->approval_step);
        $this->assertSame(0, $this->hr->unreadNotifications()->where('data->kind', HrNotice::REQUISITION_WAITING)->count());
        $this->assertSame(1, $this->hr2->unreadNotifications()->count());

        $decide($this->hr)->assertSessionHas('hr_error', 'You approved this requisition as the manager, so someone else in HR approves it now.');
        $this->assertSame(HrRequisition::WAITING, $requisition->fresh()->status);

        $decide($this->hr2)->assertSessionHas('hr_status', 'Approved. Candidates can now be added.');
        $this->assertSame(HrRequisition::APPROVED, $requisition->fresh()->status);
    }

    public function test_an_internal_hire_is_moved_through_a_movement_a_second_person_approves(): void
    {
        $otherCompany = HrCompany::factory()->create(['name' => 'Westwind Logistics', 'currency' => 'EUR']);
        $boss = User::factory()->role(Role::Manager)->create(['name' => 'Old Boss']);
        $employee = User::factory()->role(Role::Employee)->reportsTo($boss)->create(['email' => 'omar@example.test', 'name' => 'Omar Employee']);
        EmployeeProfile::factory()->create(['user_id' => $employee->id, 'company_id' => $otherCompany->id, 'designation' => 'Ops clerk', 'joined_on' => '2024-05-01']);
        EmployeePay::factory()->create(['user_id' => $employee->id, 'effective_on' => '2024-05-01', 'currency' => 'EUR', 'basic' => '2000.00']);

        $requisition = $this->requisition(['headcount' => 1]);
        $application = $this->application($requisition, 'Omar@Example.test');
        $offer = $this->acceptedOffer($application);

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()
            ->assertSee('This is Omar Employee, an existing account')->assertSee('Omar Employee already works here');
        $this->onboard($application)->assertSessionHas('hr_error', 'Omar@Example.test already belongs to Omar Employee. Tick the box to confirm this is the person you are hiring, or correct the candidate\'s email.');
        $this->onboard($application, ['confirm_account' => $this->manager->id])->assertSessionHas('hr_error');
        $this->assertNull($application->fresh()->hired_user_id);

        $this->onboard($application, ['confirm_account' => $employee->id])
            ->assertSessionHas('hr_status', 'Omar Employee already works here, so their file and pay are not changed yet. A transfer from 1 Mar 2027 is waiting on the Movements page: someone else in HR, or an administrator, approves it. The requisition is filled and closed.');

        $profile = EmployeeProfile::query()->where('user_id', $employee->id)->sole();
        $this->assertSame($otherCompany->id, $profile->company_id);
        $this->assertNull($profile->grade_id);
        $this->assertSame('Ops clerk', $profile->designation);
        $this->assertSame($boss->id, $employee->fresh()->reports_to_id);
        $this->assertSame(1, EmployeePay::query()->where('user_id', $employee->id)->count());

        $movement = EmployeeMovement::query()->sole();
        $this->assertSame($employee->id, $movement->user_id);
        $this->assertSame('transfer', $movement->kind);
        $this->assertSame(EmployeeMovement::PENDING, $movement->status);
        $this->assertSame('2027-03-01', $movement->effective_on->toDateString());
        $this->assertSame('Internal hire: Sales executive', $movement->reason);
        $this->assertSame($this->hr->id, $movement->created_by);
        $this->assertSame($this->company->id, $movement->changes['company_id']['to']);
        $this->assertSame($this->grade->id, $movement->changes['grade_id']['to']);
        $this->assertSame($this->manager->id, $movement->changes['reports_to_id']['to']);
        $pay = json_decode((string) $movement->pay_change, true);
        $this->assertSame('EUR', $pay['currency']);
        $this->assertSame((string) $offer->basic, $pay['basic']);

        $movements = app(Movements::class);
        $this->assertFalse($movements->canApprove($this->hr, $movement));
        $this->assertTrue($movements->canApprove($this->hr2, $movement));

        $application->refresh();
        $this->assertSame('hired', $application->stage);
        $this->assertSame($employee->id, $application->hired_user_id);
        $this->assertSame(HrRequisition::CLOSED, $requisition->fresh()->status);
        $this->assertSame(0, $employee->employeeTasks()->count());
    }

    /** @param  array<string, mixed>  $attributes */
    private function requisition(array $attributes = []): HrRequisition
    {
        return HrRequisition::factory()->approved()->create([
            'title' => 'Sales executive', 'company_id' => $this->company->id, 'grade_id' => $this->grade->id,
            'requested_by' => $this->manager->id, 'hiring_manager_id' => $this->manager->id, ...$attributes,
        ]);
    }

    private function application(HrRequisition $requisition, string $email, string $stage = 'offer'): HrApplication
    {
        return HrApplication::factory()->create([
            'requisition_id' => $requisition->id,
            'candidate_id' => HrCandidate::factory()->create(['email' => $email])->id,
            'stage' => $stage,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function onboard(HrApplication $application, array $data = []): TestResponse
    {
        return $this->actingAsStaff($this->hr)->post(route('hr.hiring.applications.onboard', $application), $data);
    }

    /** @param  array<string, mixed>  $pay */
    private function prepareOffer(HrApplication $application, array $pay): TestResponse
    {
        return $this->actingAsStaff($this->hr)->post(route('hr.hiring.offers.store', $application), [
            'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, ...$pay,
        ]);
    }

    private function acceptedOffer(HrApplication $application): HrOffer
    {
        return $this->offer($application, HrOffer::ACCEPTED);
    }

    private function offer(HrApplication $application, string $status): HrOffer
    {
        return HrOffer::query()->create([
            'application_id' => $application->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, 'notice_months' => 2, 'currency' => 'EUR', 'basic' => '3000.00', 'housing' => '500.00',
            'transport' => '0.00', 'other' => '0.00', 'range_check' => 'none', 'status' => $status, 'prepared_by' => $this->hr->id,
            'letter_body' => 'Welcome.', 'sent_at' => now(), 'answered_at' => $status === HrOffer::ACCEPTED ? now() : null,
        ]);
    }
}
