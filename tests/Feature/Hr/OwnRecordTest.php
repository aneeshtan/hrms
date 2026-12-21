<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Setup\SetupGuide;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * What someone in HR may do with their own record: keep it themselves while the People area is being set up, and ask
 * their reporting manager once it is open to everyone.
 */
class OwnRecordTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $manager;

    private User $hr;

    private User $secondHr;

    private HrCompany $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Ada Admin']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->hr = User::factory()->role(Role::HumanResources)->reportsTo($this->manager)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE']);
    }

    public function test_after_launch_hr_cannot_change_their_own_record_directly(): void
    {
        $this->actingAsStaff($this->hr);

        $this->put(route('hr.people.file.organisation', $this->hr), ['company_id' => $this->company->id, 'employment_type' => 'employee'])->assertSessionHas('hr_error');
        $this->put(route('hr.people.file.personal', $this->hr), ['nationality' => 'Jordanian'])->assertSessionHas('hr_error');
        $this->put(route('hr.people.file.bank', $this->hr), ['bank_name' => 'Mashreq'])->assertSessionHas('hr_error');
        $this->put(route('hr.people.update', $this->hr), ['annual_leave_days' => 60])->assertSessionHas('hr_error');
        $this->post(route('hr.people.pay.store', $this->hr), ['effective_on' => '2027-01-01', 'currency' => 'USD', 'basic' => 9000, 'reason' => 'Review'])->assertSessionHas('hr_error');
        $this->post(route('hr.adjustments.store', $this->hr), ['year' => 2027, 'days' => 9, 'note' => 'Extra'])->assertSessionHas('hr_error');

        $this->assertSame(0, EmployeeProfile::query()->where('user_id', $this->hr->id)->count());
        $this->assertSame(0, EmployeePay::query()->count());
        $this->assertSame(0, $this->hr->leaveAdjustments()->count());
        $this->assertStringNotContainsString($this->hr->email, app(SetupGuide::class)->staffList($this->hr));
        $this->get(route('hr.people.file', $this->hr))->assertOk()->assertSee('Ask for a change to your file')->assertSee('once Mona Manager approves what you send')->assertSee('Job and employment details')->assertDontSee('Record a pay change');
        $this->get(route('hr.index', ['person' => $this->hr->id]))->assertOk()->assertSee('This is your own file.');
    }

    public function test_after_launch_the_manager_of_someone_in_hr_decides_their_changes(): void
    {
        $ask = fn (array $data) => $this->actingAsStaff($this->hr)->post(route('hr.people.change-requests.store', $this->hr), $data);
        $decide = fn (User $user, EmployeeChangeRequest $request, string $action, ?string $note = null) => $this->actingAsStaff($user)
            ->put(route('hr.change-requests.decide', $request), ['action' => $action, 'note' => $note, 'from' => 'centre']);

        $ask(['kind' => 'job', 'company_id' => $this->company->id, 'employment_type' => 'employee', 'designation' => 'HR lead', 'joined_on' => '2024-03-01', 'annual_leave_days' => 25])
            ->assertSessionHas('hr_status', 'Your request is sent to Mona Manager. Your file changes when it is approved.');
        $job = EmployeeChangeRequest::query()->sole();
        $this->assertEqualsCanonicalizing(['company_id', 'designation', 'joined_on', 'annual_leave_days'], array_keys($job->proposed()));

        // Only the manager is told, and only the manager or an administrator decides.
        $this->assertSame(HrNotice::CHANGE_REQUESTED, $this->manager->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(0, $this->secondHr->unreadNotifications()->count());
        $decide($this->hr, $job, 'approve')->assertSessionHas('hr_error', 'This is your own request, so your manager, Mona Manager, decides it.');
        $decide($this->secondHr, $job, 'approve')->assertSessionHas('hr_error', 'Hana HR is in HR, so their manager, Mona Manager, decides this.');
        $this->assertTrue($job->fresh()->isPending());

        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()
            ->assertSee('Staff file changes waiting for your decision (1)')->assertSee('Westwind Gulf')->assertSee('HR lead');
        $decide($this->manager, $job, 'approve')->assertRedirect(route('hr.index').'#decide-changes')->assertSessionHas('hr_status');
        $file = EmployeeProfile::query()->where('user_id', $this->hr->id)->sole();
        $this->assertSame([$this->company->id, 'HR lead', '2024-03-01'], [$file->company_id, $file->designation, $file->joined_on->toDateString()]);

        $ask(['kind' => 'pay', 'effective_on' => '2027-05-01', 'currency' => 'USD', 'basic' => 3500, 'reason' => 'Yearly review'])->assertSessionHas('hr_status');
        $pay = EmployeeChangeRequest::query()->where('kind', 'pay')->sole();
        $decide($this->manager, $pay, 'approve')->assertSessionHas('hr_status');
        $row = EmployeePay::query()->sole();
        $this->assertSame([$this->hr->id, $this->manager->id, 3500.0], [$row->user_id, $row->created_by, $row->amount('basic')]);

        $ask(['kind' => 'bank', 'bank_name' => 'Mashreq', 'bank_account' => 'AE01'])->assertSessionHas('hr_status');
        $bank = EmployeeChangeRequest::query()->where('kind', 'bank')->sole();
        $decide($this->manager, $bank, 'decline', 'Send the bank letter first')->assertSessionHas('hr_status');
        $this->assertNull($file->fresh()->bank_name);
    }

    public function test_only_people_in_hr_ask_for_job_and_pay_changes_and_managers_do_not_decide_for_other_staff(): void
    {
        $person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
        $send = fn (array $data) => $this->actingAsStaff($person)->post(route('hr.people.change-requests.store', $person), $data);

        $send(['kind' => 'pay', 'effective_on' => '2027-05-01', 'currency' => 'USD', 'basic' => 9999, 'reason' => 'Please'])->assertSessionHasErrors('kind');
        $send(['kind' => 'bank', 'bank_name' => 'Mashreq', 'bank_account' => 'AE01'])->assertSessionHas('hr_status');
        $request = EmployeeChangeRequest::query()->sole();

        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertDontSee('Staff file changes waiting');
        $this->actingAsStaff($this->manager)->put(route('hr.change-requests.decide', $request), ['action' => 'approve'])->assertForbidden();
        $this->actingAsStaff($person)->get(route('hr.people.file', $person))->assertOk()->assertDontSee('Job and employment details');
    }
}
