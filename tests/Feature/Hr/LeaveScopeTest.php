<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveImport\PastLeave;
use App\Hr\LeaveRules\CompOff;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrCompOffCredit;
use App\Models\HrGrade;
use App\Models\HrHoliday;
use App\Models\HrLeaveType;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Leave in a group of several companies and countries: HR of a country or company cancel, ask for, decide, carry
 * forward and import the leave of their own people only, change only the leave rules and holidays of what they look
 * after in full, and are the ones told about their people's requests. HR of the whole group works as before.
 */
class LeaveScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $gulfTwo;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $gulfCompanyHr;

    private User $omanViewer;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 2 February 2027, mid-morning in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->gulfTwo = HrCompany::factory()->create(['name' => 'SAMPLE Gulf Two', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->gulfCompanyHr = User::factory()->role(Role::Employee)->create(['name' => 'Cyrus Company']);
        HrAccessGrant::factory()->holder($this->gulfCompanyHr)->company($this->gulf)->create();
        $this->omanViewer = User::factory()->role(Role::Manager)->create(['name' => 'Victor Viewer']);
        HrAccessGrant::factory()->holder($this->omanViewer)->country('OM')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Sami Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman');
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    private function approvedLeave(User $person): LeaveRequest
    {
        return LeaveRequest::factory()->approved()->create(['user_id' => $person->id, 'type' => LeaveType::Annual, 'starts_on' => '2027-01-11', 'ends_on' => '2027-01-12', 'days' => 2]);
    }

    /** @param  array<string, mixed>  $changes */
    private function addType(User $user, array $changes = []): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.leave-rules.types.store'), [
            'key' => 'paternity', 'label' => 'Paternity leave', 'counting' => 'inherit', 'paid' => 'full',
            'half_day_allowed' => 1, 'is_active' => 1, 'status' => 'confirmed', ...$changes,
        ]);
    }

    public function test_hr_cancels_the_leave_of_their_own_people_only(): void
    {
        $gulfLeave = $this->approvedLeave($this->inGulf);
        $omanLeave = $this->approvedLeave($this->inOman);

        $this->actingAsStaff($this->gulfHr)->delete(route('hr.leave.cancel', $omanLeave))->assertSessionHas('hr_error');
        $this->assertSame(LeaveStatus::Approved, $omanLeave->fresh()->status);
        $this->actingAsStaff($this->omanViewer)->delete(route('hr.leave.cancel', $omanLeave))->assertSessionHas('hr_error');

        $this->actingAsStaff($this->gulfHr)->delete(route('hr.leave.cancel', $gulfLeave))->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Cancelled, $gulfLeave->fresh()->status);

        $this->actingAsStaff($this->groupHr)->delete(route('hr.leave.cancel', $omanLeave))->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Cancelled, $omanLeave->fresh()->status);
    }

    public function test_hr_asks_for_leave_on_behalf_of_their_own_people_only(): void
    {
        $manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->inGulf->forceFill(['reports_to_id' => $manager->id])->save();
        $this->inOman->forceFill(['reports_to_id' => $manager->id])->save();
        $ask = fn (User $actor, User $for): TestResponse => $this->actingAsStaff($actor)->post(route('hr.leave.behalf'), ['behalf' => [
            'user_id' => $for->id, 'type' => 'sick', 'starts_on' => '2027-02-02', 'ends_on' => '2027-02-03', 'reason' => 'In hospital',
        ]]);

        $ask($this->gulfHr, $this->inOman)->assertSessionHasErrors('behalf.user_id');
        $this->assertSame(0, LeaveRequest::query()->count());

        $ask($this->gulfHr, $this->inGulf)->assertSessionHasNoErrors()->assertSessionHas('hr_status');
        $ask($this->groupHr, $this->inOman)->assertSessionHasNoErrors()->assertSessionHas('hr_status');
        $this->assertSame(2, LeaveRequest::query()->count());
    }

    public function test_a_request_with_no_manager_goes_to_the_hr_who_look_after_the_person(): void
    {
        $omanHr = User::factory()->role(Role::Employee)->create(['name' => 'Olga Oman HR']);
        HrAccessGrant::factory()->holder($omanHr)->company($this->oman)->create();

        $deciders = app(LeaveDesk::class)->deciders($this->inGulf)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->groupHr->id, $this->gulfHr->id, $this->gulfCompanyHr->id], $deciders);
        $this->assertEqualsCanonicalizing([$this->groupHr->id, $omanHr->id], app(LeaveDesk::class)->deciders($this->inOman)->pluck('id')->all());

        $this->actingAsStaff($this->inGulf)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-09'])->assertSessionHas('hr_status');

        $this->assertSame(1, $this->gulfHr->notifications()->where('data->kind', HrNotice::LEAVE_REQUESTED)->count());
        $this->assertSame(0, $omanHr->notifications()->count());

        // Only the people's HR decides.
        $request = LeaveRequest::query()->sole();
        $this->actingAsStaff($omanHr)->put(route('hr.leave.decide', $request), ['decision' => 'approve'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave.decide', $request), ['decision' => 'approve'])->assertSessionHas('hr_status');
    }

    public function test_comp_off_credit_is_decided_by_the_persons_hr_only(): void
    {
        $gulfCredit = HrCompOffCredit::factory()->create(['user_id' => $this->inGulf->id]);
        $omanCredit = HrCompOffCredit::factory()->create(['user_id' => $this->inOman->id]);
        $compOff = app(CompOff::class);

        $this->assertSame([$gulfCredit->id], $compOff->waitingFor($this->gulfHr)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$gulfCredit->id, $omanCredit->id], $compOff->waitingFor($this->groupHr)->pluck('id')->all());
        $this->assertFalse($compOff->canDecide($this->gulfHr, $omanCredit->load('user')));
        $this->assertTrue($compOff->canDecide($this->gulfHr, $gulfCredit->load('user')));
        $this->assertFalse($compOff->canDecide($this->omanViewer, $omanCredit));

        $this->actingAsStaff($this->gulfHr)->put(route('hr.comp-off.decide', $omanCredit), ['decision' => 'approve'])->assertSessionHas('hr_error');
        $this->assertSame(HrCompOffCredit::PENDING, $omanCredit->fresh()->status);
    }

    public function test_carry_forward_runs_over_the_actors_people_or_one_company_and_is_decided_by_their_hr(): void
    {
        app(LeaveDesk::class)->saveAllowances(25, 15, $this->groupHr, carryMax: 5);
        app(LeaveDesk::class)->saveRules(false, true, $this->groupHr);
        $inBranch = $this->staffIn($this->gulfBranch, 'Bilal Branch');
        $inGulfTwo = $this->staffIn($this->gulfTwo, 'Tariq Two');
        $desk = app(LeaveDesk::class);

        try {
            $desk->carryForward(2027, $this->gulfCompanyHr, $this->oman);
            $this->fail('A company outside the scope is refused.');
        } catch (LeaveDenied $denied) {
            $this->assertStringContainsString('SAMPLE Oman is outside', $denied->getMessage());
        }

        $this->assertSame(2, $desk->carryForward(2027, $this->gulfCompanyHr, $this->gulf));
        $this->assertEqualsCanonicalizing([$this->inGulf->id, $inBranch->id], LeaveAdjustment::query()->pluck('user_id')->all());

        $this->assertSame(1, $desk->carryForward(2027, $this->gulfHr), 'Country HR reach the rest of the country, once each.');
        $this->assertTrue(LeaveAdjustment::query()->where('user_id', $inGulfTwo->id)->exists());
        $this->assertFalse(LeaveAdjustment::query()->where('user_id', $this->inOman->id)->exists());

        $carried = $desk->carryForward(2027, $this->groupHr);
        $this->assertGreaterThanOrEqual(1, $carried, 'HR of the whole group reaches everyone left.');
        $omanCarry = LeaveAdjustment::query()->where('user_id', $this->inOman->id)->sole();
        $this->assertSame(5.0, (float) $omanCarry->days);

        $this->assertNotContains($omanCarry->id, $desk->carryWaiting($this->gulfHr)->pluck('id')->all());
        $this->assertContains($omanCarry->id, $desk->carryWaiting($this->groupHr)->pluck('id')->all());
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-carry.decide', $omanCarry), ['decision' => 'approve'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-carry.decide-all'), ['decision' => 'approve'])->assertSessionHas('hr_status');
        $this->assertSame(LeaveAdjustment::PENDING, $omanCarry->fresh()->status);
        $this->assertSame(0, LeaveAdjustment::query()->where('user_id', $this->inGulf->id)->where('status', LeaveAdjustment::PENDING)->count());
    }

    public function test_leave_rules_for_everyone_belong_to_group_hr_and_a_countrys_to_hr_of_all_of_it(): void
    {
        $this->addType($this->gulfHr)->assertForbidden();
        $this->addType($this->gulfHr, ['country' => 'OM'])->assertForbidden();
        $this->addType($this->gulfHr, ['company_id' => $this->oman->id])->assertForbidden();
        $this->addType($this->gulfHr, ['country' => 'AE'])->assertSessionHas('hr_status');

        // A company's HR does not cover the whole country, but does cover their company with its branch.
        $this->addType($this->gulfCompanyHr, ['key' => 'hajj', 'label' => 'Hajj leave', 'country' => 'AE'])->assertForbidden();
        $this->addType($this->gulfCompanyHr, ['key' => 'hajj', 'label' => 'Hajj leave', 'company_id' => $this->gulf->id])->assertSessionHas('hr_status');
        $this->addType($this->groupHr, ['key' => 'study', 'label' => 'Study leave'])->assertSessionHas('hr_status');
        $this->addType($this->groupHr, ['key' => 'omani', 'label' => 'Omani national leave', 'country' => 'OM'])->assertSessionHas('hr_status');

        $study = HrLeaveType::query()->where('key', 'study')->sole();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.types.update', $study), [
            'label' => 'Changed', 'counting' => 'inherit', 'paid' => 'full', 'status' => 'confirmed', 'country' => 'AE',
        ])->assertForbidden();
        $this->assertNull($study->fresh()->country, 'A rule for everyone cannot be moved into a country by scoped HR.');

        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.settings'), ['refuse_beyond_balance' => 1])->assertForbidden();
        $this->actingAsStaff($this->groupHr)->put(route('hr.leave-rules.settings'), ['refuse_beyond_balance' => 1])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->gulfHr)->get(route('hr.leave-rules.index'))->assertOk()
            ->assertSee('Change Paternity leave (AE)')
            ->assertSee('Change Hajj leave (AE)')
            ->assertSee('Study leave')
            ->assertDontSee('Change Study leave')
            ->assertDontSee('Omani national leave')
            ->assertDontSee('Save settings');
        $this->actingAsStaff($this->groupHr)->get(route('hr.leave-rules.index'))->assertOk()
            ->assertSee('Omani national leave')
            ->assertSee('Save settings');
    }

    public function test_holidays_of_a_country_belong_to_hr_of_all_of_it(): void
    {
        $paste = fn (User $user, string $country): TestResponse => $this->actingAsStaff($user)->post(route('hr.leave-rules.holidays.store'), ['country' => $country, 'holidays' => '2027-12-02 National Day']);

        $paste($this->gulfHr, 'OM')->assertForbidden();
        $paste($this->gulfCompanyHr, 'AE')->assertForbidden();
        $paste($this->gulfHr, 'AE')->assertSessionHas('hr_status');
        $paste($this->groupHr, 'OM')->assertSessionHas('hr_status');

        $omani = HrHoliday::query()->where('country', 'OM')->sole();
        $this->actingAsStaff($this->gulfHr)->delete(route('hr.leave-rules.holidays.destroy', $omani))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.leave-rules.holidays.confirm'), ['country' => 'OM', 'year' => 2027])->assertForbidden();
        $this->assertSame(HrHoliday::DRAFT, $omani->fresh()->status);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('AE 2027')->assertDontSee('OM 2027');
        $this->actingAsStaff($this->gulfCompanyHr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('AE 2027')->assertDontSee('Confirm AE 2027');
    }

    public function test_past_leave_of_people_outside_the_scope_is_a_row_problem_and_never_saved(): void
    {
        $rows = [
            ['row' => 2, 'cells' => ['email' => $this->inGulf->email, 'employee_no' => '', 'leave_type' => 'annual', 'from' => '2027-01-11', 'to' => '2027-01-12', 'half_day' => '', 'note' => '']],
            ['row' => 3, 'cells' => ['email' => $this->inOman->email, 'employee_no' => '', 'leave_type' => 'annual', 'from' => '2027-01-11', 'to' => '2027-01-12', 'half_day' => '', 'note' => '']],
        ];
        $pastLeave = app(PastLeave::class);

        $checked = $pastLeave->check($rows, $this->gulfHr);
        $this->assertSame(1, $checked['with_errors']);
        $this->assertSame([], $checked['rows'][0]['problems']);
        // Someone outside the scope reads exactly like an email with no account: the file never confirms they exist.
        $this->assertStringContainsString('account with this email', $checked['rows'][1]['problems'][0]);
        $this->assertNotSame('Omar Oman', $checked['rows'][1]['name'], 'The name of someone outside the scope is not shown.');

        try {
            $pastLeave->save($rows, $this->gulfHr);
            $this->fail('A file with a row outside the scope is not saved.');
        } catch (LeaveDenied) {
            $this->assertSame(0, LeaveRequest::query()->count());
        }

        $import = $pastLeave->save($rows, $this->groupHr);
        $this->assertSame(2, $import->requests);

        $this->assertSame([], $pastLeave->recent($this->omanViewer)->all());
        $this->assertSame([$import->id], $pastLeave->recent($this->gulfHr)->pluck('id')->all());

        try {
            $pastLeave->undo($import, $this->gulfHr);
            $this->fail('Scoped HR do not undo an import with leave outside their scope.');
        } catch (LeaveDenied) {
            $this->assertSame(2, LeaveRequest::query()->where('status', LeaveStatus::Approved->value)->count());
        }
    }

    public function test_a_country_or_company_annual_figure_beats_the_grade_but_not_a_personal_one(): void
    {
        $grade = HrGrade::factory()->create(['annual_leave_days' => 30]);
        HrLeaveType::factory()->forCountry('AE')->create(['key' => 'annual', 'label' => 'Annual leave', 'allowance_days' => 22, 'needs_balance' => true]);
        $desk = app(LeaveDesk::class);

        EmployeeProfile::query()->where('user_id', $this->inGulf->id)->update(['grade_id' => $grade->id]);
        EmployeeProfile::query()->where('user_id', $this->inOman->id)->update(['grade_id' => $grade->id]);
        $desk->forget();

        $this->assertSame(22.0, $desk->yearlyAnnualDays($this->inGulf->fresh()), 'The country figure beats the group-wide grade.');
        $this->assertSame(30.0, $desk->yearlyAnnualDays($this->inOman->fresh()), 'With no country figure the grade decides, as before.');

        EmployeeProfile::query()->where('user_id', $this->inGulf->id)->update(['annual_leave_days' => 40]);
        $this->assertSame(40.0, $desk->yearlyAnnualDays($this->inGulf->fresh()), 'A personal figure beats everything.');

        // A rule entered for everyone stays below the grade.
        HrLeaveType::factory()->create(['key' => 'annual', 'label' => 'Annual leave', 'allowance_days' => 18, 'needs_balance' => true]);
        $desk->forget();
        $this->assertSame(30.0, $desk->yearlyAnnualDays($this->inOman->fresh()));
    }

    public function test_today_follows_the_timezone_of_the_persons_company(): void
    {
        // 12:00 UTC on 2 February: 16:00 in Dubai, already 02:00 on 3 February in Kiritimati (UTC+14).
        $this->travelTo(CarbonImmutable::parse('2027-02-02 12:00:00', 'UTC'));
        $this->oman->update(['timezone' => 'Pacific/Kiritimati']);
        $this->gulf->update(['timezone' => 'Not/AZone']);
        $desk = app(LeaveDesk::class);
        $desk->forget();

        $this->assertSame('2027-02-03', $desk->todayFor($this->inOman->fresh())->toDateString());
        $this->assertSame('Pacific/Kiritimati', $desk->timezoneFor($this->inOman->fresh()));
        $this->assertSame('2027-02-02', $desk->todayFor($this->inGulf->fresh())->toDateString(), 'A zone that does not exist falls back to the office.');
        $this->assertSame('2027-02-02', $desk->todayFor(null)->toDateString());
        $this->assertSame('2027-02-02', LeaveDesk::today()->toDateString());

        // A branch with no zone of its own follows its company.
        $this->gulf->update(['timezone' => 'Pacific/Kiritimati']);
        $desk->forget();
        $this->assertSame('2027-02-03', $desk->todayFor($this->staffIn($this->gulfBranch, 'Bilal Branch')->fresh())->toDateString());
    }
}
