<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Hr\HrPages;
use App\Hr\LeaveDesk;
use App\Hr\LeaveStatus;
use App\Hr\WorkingCalendar;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The HR Centre page: asking for leave in working days, the manager's or HR's decision, balances, employee files,
 * staff documents and the daily expiry and probation warnings.
 */
class LeaveAndHrTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 2 February 2027, mid-morning in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
    }

    /** @param  array<string, mixed>  $changes */
    private function ask(User $user, array $changes = []): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.leave.store'), [
            'type' => 'annual', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-12', 'reason' => 'Family visit', ...$changes,
        ]);
    }

    public function test_leave_is_counted_in_working_days_and_goes_to_the_manager_in_the_bell(): void
    {
        app(WorkingCalendar::class)->saveHolidays([['date' => '2027-02-10', 'name' => 'Test holiday']], $this->hr);

        // Monday to the following Monday: six weekdays less the holiday, the weekend not counted.
        $this->ask($this->person, ['ends_on' => '2027-02-15'])->assertRedirect(route('hr.index').'#me')->assertSessionHas('hr_status');

        $request = LeaveRequest::query()->sole();
        $this->assertSame(5.0, $request->days);
        $this->assertSame(LeaveStatus::Pending, $request->status);
        $this->assertSame('Family visit', $request->reason);

        $bell = $this->manager->unreadNotifications()->sole();
        $this->assertSame(HrNotice::LEAVE_REQUESTED, $bell->data['kind']);
        $this->assertSame('Leave request from Sami Staff', $bell->data['title']);
        $this->assertSame(0, $this->hr->unreadNotifications()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'leave_requested')->count());
    }

    public function test_a_person_without_a_manager_is_decided_by_hr_and_half_days_and_clashes_are_checked(): void
    {
        $this->ask($this->manager, ['starts_on' => '2027-02-09', 'ends_on' => '2027-02-09', 'half_day' => '1']);
        $this->assertSame(0.5, LeaveRequest::query()->sole()->days);
        $this->assertSame(HrNotice::LEAVE_REQUESTED, $this->hr->unreadNotifications()->sole()->data['kind']);

        $this->ask($this->manager, ['starts_on' => '2027-02-08', 'ends_on' => '2027-02-10'])->assertSessionHas('hr_error');
        $this->ask($this->manager, ['starts_on' => '2027-02-13', 'ends_on' => '2027-02-14'])
            ->assertSessionHas('hr_error', 'Those dates have no working days: they fall on a weekend or a public holiday.');
        $this->ask($this->manager, ['starts_on' => '2027-02-15', 'ends_on' => '2027-02-16', 'half_day' => '1'])->assertSessionHas('hr_error');
        $this->ask($this->manager, ['ends_on' => '2027-02-01'])->assertSessionHasErrors('ends_on');

        $this->assertSame(1, LeaveRequest::query()->count());
    }

    public function test_the_manager_or_hr_decides_and_nobody_else_and_the_balance_follows(): void
    {
        $this->ask($this->person);
        $request = LeaveRequest::query()->sole();
        $outsider = User::factory()->role(Role::Employee)->create();

        $decide = fn (User $user, string $decision, ?string $note = null) => $this->actingAsStaff($user)
            ->put(route('hr.leave.decide', $request), ['decision' => $decision, 'note' => $note]);

        $decide($outsider, 'approve')->assertSessionHas('hr_error');
        $decide($this->person, 'approve')->assertSessionHas('hr_error');
        $decide($this->manager, 'decline')->assertSessionHasErrors('note');
        $this->assertSame(LeaveStatus::Pending, $request->fresh()->status);

        $balance = app(LeaveDesk::class)->balance($this->person, 2027);
        $this->assertSame(['allowance' => 25.0, 'adjusted' => 0.0, 'earned' => 25.0, 'taken' => 0.0, 'waiting' => 5.0, 'left' => 25.0, 'available' => 25.0], array_diff_key($balance['annual'], ['label' => 1]));

        $decide($this->manager, 'approve')->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Approved, $request->fresh()->status);
        $this->assertSame($this->manager->id, $request->fresh()->decided_by);
        $this->assertSame('Leave approved', $this->person->unreadNotifications()->sole()->data['title']);
        $this->assertSame(20.0, app(LeaveDesk::class)->balance($this->person->fresh(), 2027)['annual']['left']);

        $decide($this->hr, 'decline', 'Too late')->assertSessionHas('hr_error');

        // HR decides anyone's request, and a person's own allowance replaces the office one.
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'annual_leave_days' => 30]);
        $this->ask($this->person, ['type' => 'sick', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-02']);
        $sick = LeaveRequest::query()->latest('id')->first();
        $this->actingAsStaff($this->hr)->put(route('hr.leave.decide', $sick), ['decision' => 'decline', 'note' => 'No certificate'])->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Declined, $sick->fresh()->status);

        $balance = app(LeaveDesk::class)->balance($this->person->fresh(), 2027);
        $this->assertSame(25.0, $balance['annual']['left']);
        $this->assertSame(15.0, $balance['sick']['left']);
    }

    public function test_a_person_cancels_their_own_leave_before_it_starts_and_hr_cancels_any(): void
    {
        $upcoming = LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-08']);
        $started = LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-03', 'days' => 3]);

        $this->actingAsStaff($this->manager)->delete(route('hr.leave.cancel', $upcoming))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->delete(route('hr.leave.cancel', $started))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->delete(route('hr.leave.cancel', $upcoming))->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Cancelled, $upcoming->fresh()->status);

        // Leave that starts today has started: the person can no longer withdraw it.
        $today = LeaveRequest::factory()->approved()->create(['user_id' => $this->person->id, 'starts_on' => '2027-02-02', 'ends_on' => '2027-02-02']);
        $this->actingAsStaff($this->person)->delete(route('hr.leave.cancel', $today))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Away now');

        $this->actingAsStaff($this->hr)->delete(route('hr.leave.cancel', $started))->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Cancelled, $started->fresh()->status);
    }

    public function test_someone_in_hr_cancels_their_own_leave_only_as_any_employee_would(): void
    {
        $otherHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $started = LeaveRequest::factory()->approved()->create(['user_id' => $this->hr->id, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-03', 'days' => 3]);
        $upcoming = LeaveRequest::factory()->approved()->create(['user_id' => $this->hr->id, 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-08']);

        $this->actingAsStaff($this->hr)->delete(route('hr.leave.cancel', $started))->assertSessionHas('hr_error', 'This leave can no longer be cancelled here. Ask HR.');
        $this->assertSame(LeaveStatus::Approved, $started->fresh()->status);

        $this->actingAsStaff($this->hr)->delete(route('hr.leave.cancel', $upcoming))->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Cancelled, $upcoming->fresh()->status);

        $this->actingAsStaff($otherHr)->delete(route('hr.leave.cancel', $started))->assertSessionHas('hr_status');
        $this->assertSame(LeaveStatus::Cancelled, $started->fresh()->status);
    }

    public function test_everyone_opens_the_page_for_their_own_leave_and_only_hr_sees_the_people_records(): void
    {
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-08']);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->hr->id, 'type' => 'sick', 'starts_on' => '2027-02-03', 'ends_on' => '2027-02-04', 'days' => 2]);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Visa, 'number' => 'V-778899', 'expires_on' => '2027-02-20']);

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()
            ->assertSee('My leave in 2027')
            ->assertSee('Goes to Mona Manager.')
            ->assertSee('Hana HR')
            ->assertDontSee('Sick leave</td>', false)
            ->assertSee('Visa / work permit')
            ->assertSee('18 days left')
            ->assertDontSee('V-778899')
            ->assertDontSee('Needs HR attention')
            ->assertDontSee('Waiting for your decision')
            ->assertSee('href="'.route('hr.index').'"', false);

        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()
            ->assertSee('Waiting for your decision (1)')
            ->assertSee('Sami Staff')
            ->assertDontSee('Needs HR attention');

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()
            ->assertSee('Needs HR attention (1)')
            ->assertSee('Visa / work permit expires on 20 Feb 2027')
            ->assertDontSee('V-778899')
            ->assertSee('Headcount 3');

        // The document's number is on the person's own records, opened one person at a time.
        $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->person->id]))->assertOk()->assertSee('V-778899');
        $this->actingAsStaff($this->manager)->get(route('hr.index', ['person' => $this->person->id]))->assertOk()->assertDontSee('V-778899');
    }

    public function test_hr_keeps_the_employee_file_and_documents_and_others_cannot(): void
    {
        $file = [
            'employee_no' => 'WT-0042', 'joined_on' => '2026-11-01', 'probation_ends_on' => '2027-05-01', 'nationality' => 'Indian',
            'annual_leave_days' => '30', 'emergency_contact' => 'Rina, 050 000 0000',
        ];

        $this->actingAsStaff($this->manager)->put(route('hr.people.update', $this->person), $file)->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.documents.store', $this->person), ['kind' => 'passport'])->assertForbidden();
        $this->actingAsStaff($this->manager)->put(route('hr.allowances.update'), ['annual' => 10, 'sick' => 5])->assertForbidden();

        $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->person), $file)->assertSessionHas('hr_status');
        $profile = EmployeeProfile::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame('WT-0042', $profile->employee_no);
        $this->assertSame('2027-05-01', $profile->probation_ends_on->toDateString());
        $this->assertSame(30.0, $profile->annual_leave_days);
        $this->assertSame('Rina, 050 000 0000', $profile->emergency_contact);
        $this->assertNotSame('Rina, 050 000 0000', DB::table('employee_profiles')->value('emergency_contact'));

        $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->manager), ['employee_no' => 'WT-0042'])->assertSessionHasErrors('employee_no');

        // A person changes only their own private contact, never the HR facts.
        $this->actingAsStaff($this->person)->put(route('hr.me.update'), ['personal_phone' => '055 111 2222', 'employee_no' => 'HACK', 'annual_leave_days' => 90]);
        $profile->refresh();
        $this->assertSame('055 111 2222', $profile->personal_phone);
        $this->assertSame('WT-0042', $profile->employee_no);
        $this->assertSame(30.0, $profile->annual_leave_days);

        $store = fn (array $document) => $this->actingAsStaff($this->hr)->post(route('hr.documents.store', $this->person), $document);
        $store(['kind' => 'passport', 'number' => 'P111', 'expires_on' => '2027-03-01'])->assertSessionHas('hr_status');
        $store(['kind' => 'passport', 'number' => 'P222', 'expires_on' => '2037-03-01']);
        $store(['kind' => 'other', 'number' => 'Driving licence']);
        $store(['kind' => 'other', 'number' => 'Port pass']);

        $this->assertSame(3, EmployeeDocument::query()->count());
        $passport = EmployeeDocument::query()->where('kind', 'passport')->sole();
        $this->assertSame('P222', $passport->number);
        $this->assertSame('2037-03-01', $passport->expires_on->toDateString());

        $this->actingAsStaff($this->person)->delete(route('hr.documents.destroy', $passport))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.documents.destroy', $passport))->assertSessionHas('hr_status');
        $this->assertSame(2, EmployeeDocument::query()->count());

        $this->actingAsStaff($this->hr)->put(route('hr.allowances.update'), ['annual' => 22, 'sick' => 10])->assertSessionHas('hr_status');
        $this->assertSame(['annual' => 22.0, 'sick' => 10.0], app(LeaveDesk::class)->allowances());
        $this->assertGreaterThanOrEqual(1, AuditLog::query()->where('action', 'employee_file_saved')->count());
    }

    public function test_the_daily_run_warns_once_per_stage_about_documents_and_probation(): void
    {
        $visa = EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Visa, 'expires_on' => '2027-03-01']);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2030-01-01']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'probation_ends_on' => '2027-02-10']);

        $this->artisan('hr:alerts')->expectsOutput('2 HR warnings raised.');

        $mine = $this->person->unreadNotifications()->get();
        $this->assertCount(1, $mine);
        $this->assertSame('Your visa / work permit expires on 1 Mar 2027', $mine->first()->data['title']);
        $this->assertSame(
            ['Sami Staff: probation ends on 10 Feb 2027', 'Sami Staff: visa / work permit expires on 1 Mar 2027'],
            $this->hr->unreadNotifications()->get()->pluck('data.title')->sort()->values()->all(),
        );
        $this->assertSame(['Sami Staff: probation ends on 10 Feb 2027'], $this->manager->unreadNotifications()->get()->pluck('data.title')->all());
        $this->assertSame('30', $visa->fresh()->alert_stage);

        $this->artisan('hr:alerts')->expectsOutput('0 HR warnings raised.');

        // Seven days out, then expired: one more warning each time.
        $this->travelTo(CarbonImmutable::parse('2027-02-23 06:00:00', 'UTC'));
        $this->artisan('hr:alerts')->expectsOutput('1 HR warning raised.');
        $this->travelTo(CarbonImmutable::parse('2027-03-02 06:00:00', 'UTC'));
        $this->artisan('hr:alerts')->expectsOutput('1 HR warning raised.');
        $this->assertSame('expired', $visa->fresh()->alert_stage);
        $this->assertContains('Your visa / work permit has expired', $this->person->unreadNotifications()->get()->pluck('data.title')->all());
        $this->assertCount(3, $this->person->unreadNotifications()->get());

        // Renewing the document clears the warning so the new date is watched afresh.
        $this->actingAsStaff($this->hr)->post(route('hr.documents.store', $this->person), ['kind' => 'visa', 'expires_on' => '2029-03-01']);
        $this->assertNull($visa->fresh()->alert_stage);

        // An extended probation is watched again to its new date; one that ended yesterday reads as ended.
        $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->person), ['probation_ends_on' => '2027-03-10', 'probation_outcome' => 'extended']);
        $this->artisan('hr:alerts')->expectsOutput('1 HR warning raised.');
        $this->travelTo(CarbonImmutable::parse('2027-03-11 06:00:00', 'UTC'));
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertSee('Probation ended on 10 Mar 2027 (extended)');

        // The only person in HR has no manager: the administrators are told, so the request is not left unseen.
        $admin = User::factory()->role(Role::Administrator)->create();
        $this->ask($this->hr, ['starts_on' => '2027-04-05', 'ends_on' => '2027-04-05']);
        $this->assertSame('Leave request from Hana HR', $admin->unreadNotifications()->sole()->data['title']);

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'hr:alerts'));
        $this->assertSame('15 8 * * *', $event->expression);
    }

    public function test_the_leave_form_knows_the_days_off_and_the_people_pages_are_grouped(): void
    {
        app(WorkingCalendar::class)->saveHolidays([['date' => '2027-02-10', 'name' => 'Test holiday']], $this->hr);

        $page = $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk();
        $form = $page->viewData('leaveForm');

        $this->assertSame('Test holiday', $form['off']['2027-02-10'], 'A public holiday is named.');
        $this->assertSame('', $form['off']['2027-02-06'], 'A Saturday is a weekend day.');
        $this->assertArrayNotHasKey('2027-02-08', $form['off'], 'A Monday is worked.');
        $this->assertSame($page->viewData('balance')['annual']['left'], $form['types']['annual']['left'], 'Each kind of leave carries what is left of it.');
        $this->assertFalse($form['types']['annual']['calendar']);
        $this->assertSame([], $page->viewData('suggestions')['nationalities'], 'Only HR is offered nationalities.');
        $page->assertSee('id="tab-leave"', false)->assertDontSee('id="tab-people"', false);

        $grouped = app(HrPages::class)->groupedFor($this->hr);
        $this->assertSame(['me', 'together', 'team', 'desk'], array_keys($grouped));
        $this->assertSame('HR Centre', $grouped['me']['pages'][0]['label']);
        $this->assertArrayNotHasKey('desk', app(HrPages::class)->groupedFor($this->person), 'The HR desk is for HR only.');

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()
            ->assertSee('id="tab-people"', false)
            ->assertSee('<option value="Indian">', false);
    }

    public function test_hr_sees_each_persons_leave_request_by_request_imported_ones_marked(): void
    {
        LeaveRequest::factory()->create(['user_id' => $this->person->id, 'type' => 'annual', 'status' => 'approved', 'starts_on' => '2027-01-11', 'ends_on' => '2027-01-12', 'days' => 2]);

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertDontSee('id="leave-'.$this->person->id.'"', false);
        $page = $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->person->id]))->assertOk()
            ->assertSee('id="leave-'.$this->person->id.'"', false)
            ->assertSee('Every request in 2027 (1)');
        $this->assertStringContainsString('11', str($page->getContent())->after('Every request in 2027 (1)')->before('</details>')->toString());
        $this->actingAsStaff($this->hr)->get(route('hr.leave-import.index'))->assertOk()->assertSee('is listed request by request');
    }
}
