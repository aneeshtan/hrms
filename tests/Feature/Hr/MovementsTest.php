<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Movements\CustomFields;
use App\Hr\Movements\History;
use App\Hr\Movements\Movements;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeeCustomValue;
use App\Models\EmployeeDependant;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCustomField;
use App\Models\HrGrade;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Movements with a maker and an approver, career history, rehires, extra staff file fields and change requests. */
class MovementsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $manager;

    private User $person;

    private User $other;

    private HrCompany $company;

    private HrGrade $gradeA;

    private HrGrade $gradeB;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 14 April 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'country' => 'AE', 'employee_no_prefix' => 'AE', 'employee_no_next' => 7]);
        $this->gradeA = HrGrade::factory()->create(['code' => 'A', 'name' => 'Grade A']);
        $this->gradeB = HrGrade::factory()->create(['code' => 'B', 'name' => 'Grade B']);

        EmployeeProfile::factory()->create([
            'user_id' => $this->person->id,
            'employee_no' => 'AE0001',
            'joined_on' => '2025-01-06',
            'company_id' => $this->company->id,
            'grade_id' => $this->gradeA->id,
            'designation' => 'Sales executive',
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function raise(User $actor, array $changes = [], ?User $about = null): TestResponse
    {
        return $this->actingAsStaff($actor)->post(route('hr.movements.store'), [
            'member' => ($about ?? $this->person)->id,
            'kind' => 'promotion',
            'effective_on' => '2027-04-01',
            'reason' => 'Yearly review, agreed with Mona',
            'company_id' => $this->company->id,
            'grade_id' => $this->gradeA->id,
            'designation' => 'Sales executive',
            'employment_type' => 'employee',
            'reports_to_id' => $this->manager->id,
            ...$changes,
        ]);
    }

    private function decide(User $actor, EmployeeMovement $movement, string $action = 'approve', ?string $note = null): TestResponse
    {
        return $this->actingAsStaff($actor)->put(route('hr.movements.decide', $movement), ['action' => $action, 'note' => $note]);
    }

    public function test_the_movements_page_is_for_hr_and_the_file_page_shows_career_history_to_staff(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.movements.index'))->assertForbidden();
        $this->raise($this->person)->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee('Movements');

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('Career history')->assertSee('No movements are recorded')->assertSee('Ask HR to change your details');

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertSee('Movements');
        $this->actingAsStaff($this->hr)->get(route('hr.movements.index'))->assertOk()
            ->assertSee('Prepare a movement')->assertSee('Nothing is waiting')->assertSee('Nobody is waiting for a change')->assertDontSee('Send for approval');
        $this->actingAsStaff($this->hr)->get(route('hr.movements.index', ['member' => $this->person->id]))->assertOk()
            ->assertSee('Send for approval')->assertSee('Sales executive')->assertSee('Correction (fixing a wrong entry)')->assertDontSee('Give them a new employee number');
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('Prepare a movement for Sami Staff')->assertDontSee('Ask HR to change your details');
    }

    public function test_a_movement_needs_a_reason_a_real_change_and_someone_else_as_its_subject(): void
    {
        $this->raise($this->hr, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->raise($this->hr, ['kind' => 'sideways'])->assertSessionHasErrors('kind');
        $this->raise($this->hr)->assertSessionHas('hr_error', 'Nothing changes. Change at least one field, or enter new pay.');
        $this->raise($this->hr, ['kind' => 'pay_change'])->assertSessionHas('hr_error', 'Enter the new pay for a pay change.');
        $this->raise($this->hr, ['reports_to_id' => $this->person->id])->assertSessionHas('hr_error', 'Choose someone other than Sami Staff themselves.');
        $this->raise($this->hr, ['designation' => 'Head of HR'], $this->hr)->assertSessionHas('hr_error', 'Someone else in HR, or an administrator, prepares a movement about you.');
        $this->raise($this->hr, ['kind' => 'rehire', 'designation' => 'Back again'])->assertSessionHas('hr_error');

        $this->assertSame(0, EmployeeMovement::query()->count());
    }

    public function test_the_maker_cannot_approve_and_a_second_hr_person_applies_it_at_once(): void
    {
        $admin = User::factory()->role(Role::Administrator)->create(['name' => 'Adel Admin']);
        $sales = Department::factory()->create(['name' => 'Key accounts']);

        $this->raise($this->hr, [
            'grade_id' => $this->gradeB->id,
            'designation' => 'Senior sales executive',
            'department_id' => $sales->id,
            'reports_to_id' => $this->other->id,
            'pay_currency' => 'usd',
            'pay_basic' => '5500',
            'pay_housing' => '1250',
        ])->assertRedirect(route('hr.movements.index').'#waiting')->assertSessionHas('hr_status');

        $movement = EmployeeMovement::query()->sole();
        $this->assertSame(EmployeeMovement::PENDING, $movement->status);
        $this->assertSame($this->hr->id, $movement->created_by);
        $this->assertChange($this->gradeA->id, $this->gradeB->id, $movement->changes['grade_id']);
        $this->assertEqualsCanonicalizing(['grade_id', 'designation', 'department_id', 'reports_to_id'], array_keys($movement->changes));

        // Pay is not readable from the plain column, nor from the encrypted one as stored.
        $stored = DB::table('employee_movements')->first();
        $this->assertStringNotContainsString('5500', (string) $stored->changes);
        $this->assertStringNotContainsString('basic', (string) $stored->changes);
        $this->assertStringNotContainsString('5500', (string) $stored->pay_change);
        $this->assertSame('5500.00', $movement->pay()['basic']);
        $this->assertSame('USD', $movement->pay()['currency']);

        // The other HR person is asked; the administrator is not while there is one.
        $this->assertSame(HrNotice::MOVEMENT_WAITING, $this->secondHr->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(0, $admin->unreadNotifications()->count());
        $this->assertSame(0, $this->hr->unreadNotifications()->count());

        $this->actingAsStaff($this->hr)->get(route('hr.movements.index'))->assertOk()
            ->assertSee('You prepared this')->assertSee('Senior sales executive')->assertSee('B · Grade B')->assertSee('Key accounts');
        $this->decide($this->person, $movement)->assertForbidden();
        $this->decide($this->hr, $movement)->assertSessionHas('hr_error', 'Someone else in HR, or an administrator, decides a movement you prepared.');
        $this->decide($this->hr, $movement, 'decline', 'No')->assertSessionHas('hr_error');
        $this->assertSame(EmployeeMovement::PENDING, $movement->fresh()->status);
        $this->assertSame('Sales executive', $this->person->employeeProfile()->first()->designation);

        $this->decide($this->secondHr, $movement)->assertSessionHas('hr_status', 'The movement is approved and applied to the staff file.');

        $movement->refresh();
        $profile = $this->person->employeeProfile()->first();
        $this->assertSame([EmployeeMovement::APPLIED, $this->secondHr->id], [$movement->status, $movement->decided_by]);
        $this->assertNotNull($movement->applied_at);
        $this->assertSame([$this->gradeB->id, 'Senior sales executive'], [$profile->grade_id, $profile->designation]);
        $this->assertSame([$sales->id, $this->other->id], [$this->person->fresh()->department_id, $this->person->fresh()->reports_to_id]);

        $pay = EmployeePay::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['2027-04-01', '5500.00', '1250.00', $this->secondHr->id], [$pay->effective_on->toDateString(), $pay->basic, $pay->housing, $pay->created_by]);

        // The person and their new manager are told, without a figure; the manager is not told about pay at all.
        $toPerson = $this->person->unreadNotifications()->get()->firstWhere('data.kind', HrNotice::MOVEMENT_APPLIED)->data;
        $toManager = $this->other->unreadNotifications()->sole()->data;
        $this->assertSame('Your promotion is in effect', $toPerson['title']);
        $this->assertStringContainsString('grade, designation, department, reports to', $toPerson['body']);
        $this->assertStringNotContainsString('5500', $toPerson['body'].$toManager['body']);
        $this->assertStringNotContainsString('5,500', $toPerson['body'].$toManager['body']);
        $this->assertStringNotContainsString('pay', strtolower($toManager['body']));

        // Nothing about the amounts is in the audit log.
        $this->assertSame(1, AuditLog::query()->where('action', 'employee_movement_applied')->count());
        $this->assertStringNotContainsString('5500', (string) AuditLog::query()->get()->toJson());

        // An applied movement is final.
        $this->decide($admin, $movement)->assertSessionHas('hr_error', 'This movement is already applied.');
        $this->decide($admin, $movement, 'cancel')->assertSessionHas('hr_error');

        // Career history: names, not ids. Pay is shown to the person and HR, not to the manager.
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('Promotion')->assertSee('A · Grade A')->assertSee('B · Grade B')->assertSee('Mona Manager')->assertSee('Omar Other')
            ->assertSee('$6,750.00 a month');
        $this->actingAsStaff($this->other)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('B · Grade B')->assertDontSee('6,750');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.movements.index'))->assertOk()->assertSee('Recently applied')->assertSee('$6,750.00 a month');
    }

    public function test_administrators_approve_when_there_is_only_one_hr_person_and_nobody_decides_a_movement_about_themselves(): void
    {
        $admin = User::factory()->role(Role::Administrator)->create(['name' => 'Adel Admin']);

        // Hana prepares a movement about the only other HR person: Huda cannot decide her own, so the administrator is asked.
        $this->raise($this->hr, ['designation' => 'HR lead', 'company_id' => null, 'grade_id' => null, 'reports_to_id' => null], $this->secondHr)->assertSessionHas('hr_status');
        $movement = EmployeeMovement::query()->sole();

        $this->assertSame(HrNotice::MOVEMENT_WAITING, $admin->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(0, $this->secondHr->unreadNotifications()->count());
        $this->assertSame([$admin->id], app(Movements::class)->approvers($movement)->pluck('id')->all());

        $this->decide($this->secondHr, $movement)->assertSessionHas('hr_error', 'Someone else in HR, or an administrator, decides a movement about you.');
        $this->decide($this->secondHr, $movement, 'decline')->assertSessionHasErrors('note');

        $this->decide($admin, $movement, 'decline', 'Not agreed yet')->assertSessionHas('hr_status', 'The movement is declined.');
        $this->assertSame([EmployeeMovement::DECLINED, 'Not agreed yet'], [$movement->fresh()->status, $movement->fresh()->decision_note]);
        $this->assertNull(EmployeeProfile::query()->where('user_id', $this->secondHr->id)->first());
    }

    public function test_a_future_dated_movement_waits_for_its_day_and_the_command_applies_it(): void
    {
        $this->raise($this->hr, ['kind' => 'role_change', 'effective_on' => '2027-05-01', 'designation' => 'Account manager']);
        $movement = EmployeeMovement::query()->sole();

        $this->decide($this->secondHr, $movement)->assertSessionHas('hr_status', 'The movement is approved. It reaches the staff file on 1 May 2027.');
        $this->assertSame(EmployeeMovement::APPROVED, $movement->fresh()->status);
        $this->assertSame('Sales executive', $this->person->employeeProfile()->first()->designation);
        $this->actingAsStaff($this->hr)->get(route('hr.movements.index'))->assertOk()->assertSee('Approved, not yet in effect (1)')->assertSee('Account manager');

        $this->artisan('hr:apply-movements')->expectsOutput('0 movements applied.')->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2027-04-30 12:00:00', 'UTC'));
        $this->artisan('hr:apply-movements')->expectsOutput('0 movements applied.')->assertSuccessful();
        $this->assertSame('Sales executive', $this->person->employeeProfile()->first()->designation);
        $this->assertSame(0, $this->person->unreadNotifications()->count());

        // 00:20 on 1 May in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-30 20:20:00', 'UTC'));
        $this->artisan('hr:apply-movements')->expectsOutput('1 movement applied.')->assertSuccessful();
        $this->assertSame(EmployeeMovement::APPLIED, $movement->fresh()->status);
        $this->assertSame('Account manager', $this->person->employeeProfile()->first()->designation);
        $this->assertSame('Your role change is in effect', $this->person->unreadNotifications()->sole()->data['title']);
        $this->assertSame('Role change for Sami Staff is in effect', $this->manager->unreadNotifications()->sole()->data['title']);

        $this->artisan('hr:apply-movements')->expectsOutput('0 movements applied.')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'hr:apply-movements'));
        $this->assertSame(['20 0 * * *', 'Asia/Dubai'], [$event->expression, $event->timezone]);
    }

    public function test_an_approved_movement_can_be_cancelled_before_its_day(): void
    {
        $this->raise($this->hr, ['effective_on' => '2027-06-01', 'designation' => 'Team lead']);
        $movement = EmployeeMovement::query()->sole();
        $this->decide($this->secondHr, $movement);

        $this->decide($this->person, $movement, 'cancel')->assertForbidden();
        $this->decide($this->hr, $movement, 'cancel')->assertSessionHas('hr_status', 'The movement is cancelled.');

        $this->travelTo(CarbonImmutable::parse('2027-06-02 06:00:00', 'UTC'));
        $this->artisan('hr:apply-movements')->expectsOutput('0 movements applied.');
        $this->assertSame('Sales executive', $this->person->employeeProfile()->first()->designation);
    }

    public function test_history_gives_the_organisation_fields_as_they_were_on_a_date(): void
    {
        $history = app(History::class);

        $this->raise($this->hr, ['effective_on' => '2027-02-01', 'grade_id' => $this->gradeB->id, 'designation' => 'Senior sales executive']);
        $this->decide($this->secondHr, EmployeeMovement::query()->latest('id')->first());
        $this->raise($this->hr, ['kind' => 'manager_change', 'effective_on' => '2027-04-01', 'grade_id' => $this->gradeB->id, 'designation' => 'Senior sales executive', 'reports_to_id' => $this->other->id]);
        $this->decide($this->secondHr, EmployeeMovement::query()->latest('id')->first());

        // A correction, entered later, of the designation from 1 March.
        $this->raise($this->hr, ['kind' => 'correction', 'effective_on' => '2027-03-01', 'grade_id' => $this->gradeB->id, 'designation' => 'Senior account executive', 'reports_to_id' => $this->other->id]);
        $this->decide($this->secondHr, EmployeeMovement::query()->latest('id')->first());

        $person = $this->person->fresh();
        $now = $history->asAt($person, CarbonImmutable::parse('2027-04-14'));
        $this->assertSame([$this->gradeB->id, 'Senior account executive', $this->other->id, $this->company->id], [$now['grade_id'], $now['designation'], $now['reports_to_id'], $now['company_id']]);

        $march = $history->asAt($person, CarbonImmutable::parse('2027-03-15'));
        $this->assertSame([$this->gradeB->id, 'Senior account executive', $this->manager->id], [$march['grade_id'], $march['designation'], $march['reports_to_id']]);

        $february = $history->asAt($person, CarbonImmutable::parse('2027-02-10'));
        $this->assertSame([$this->gradeB->id, 'Senior sales executive', $this->manager->id], [$february['grade_id'], $february['designation'], $february['reports_to_id']]);

        $january = $history->asAt($person, CarbonImmutable::parse('2027-01-15'));
        $this->assertSame([$this->gradeA->id, 'Sales executive', $this->manager->id], [$january['grade_id'], $january['designation'], $january['reports_to_id']]);
        $this->assertSame(['company_id', 'grade_id', 'cost_centre_id', 'designation', 'employment_type', 'dotted_line_id', 'hr_partner_id', 'department_id', 'reports_to_id', 'position_id'], array_keys($january));

        // Newest first on the file, the correction marked as one.
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSeeInOrder(['Career history', 'Manager change', 'Correction', 'Senior account executive', 'Promotion']);
        $this->assertCount(3, $history->timeline($person, false));
        $this->assertNull($history->timeline($person, false)[0]['pay']);
    }

    public function test_a_rehire_brings_someone_back_and_needs_an_administrator_when_they_are_not_to_be_rehired(): void
    {
        $admin = User::factory()->role(Role::Administrator)->create(['name' => 'Adel Admin']);
        $this->person->forceFill(['is_active' => false])->save();
        $this->person->employeeProfile()->first()->update(['left_on' => '2026-12-31', 'exit_type' => 'resignation', 'exit_reason' => 'Moved abroad', 'rehire_eligible' => false]);

        $this->actingAsStaff($this->hr)->get(route('hr.movements.index', ['member' => $this->person->id]))->assertOk()
            ->assertSee('Sami Staff has left')->assertSee('Give them a new employee number and keep AE0001 as their earlier number');

        // Someone whose account is disabled comes back only through a rehire.
        $this->raise($this->hr, ['designation' => 'Account manager'])->assertSessionHas('hr_error', 'Sami Staff\'s account is disabled. Raise a rehire to bring them back.');

        $this->raise($this->hr, ['kind' => 'rehire', 'effective_on' => '2027-04-10', 'designation' => 'Account manager', 'new_employee_no' => '1'])->assertSessionHas('hr_status');
        $movement = EmployeeMovement::query()->sole();

        $this->decide($this->secondHr, $movement)->assertSessionHas('hr_error', 'Sami Staff is marked as not to be rehired, so only an administrator approves this.');
        $this->assertSame(EmployeeMovement::PENDING, $movement->fresh()->status);
        $this->assertFalse($this->person->fresh()->is_active);

        $this->decide($admin, $movement)->assertSessionHas('hr_status', 'The movement is approved and applied to the staff file.');

        $person = $this->person->fresh();
        $profile = $person->employeeProfile()->first();
        $this->assertTrue($person->is_active);
        $this->assertSame([null, null, null, null], [$profile->left_on, $profile->exit_type, $profile->exit_reason, $profile->rehire_eligible]);
        $this->assertSame(['2027-04-10', 'AE0007', 'AE0001', 'Account manager'], [$profile->joined_on->toDateString(), $profile->employee_no, $profile->previous_employee_no, $profile->designation]);

        $changes = $movement->fresh()->changes;
        $this->assertChange('2026-12-31', null, $changes['left_on']);
        $this->assertChange('Moved abroad', null, $changes['exit_reason']);
        $this->assertChange(false, null, $changes['rehire_eligible']);
        $this->assertChange('2025-01-06', '2027-04-10', $changes['joined_on']);
        $this->assertChange('AE0001', 'AE0007', $changes['employee_no']);
        $this->assertChange(false, true, $changes['is_active']);
        $this->assertSame(1, AuditLog::query()->where('action', 'team_member_enabled')->count());

        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('Rehire')->assertSee('Last working day')->assertSee('31 Dec 2026')->assertSee('Moved abroad');
    }

    public function test_a_rehire_that_cannot_be_applied_leaves_everything_as_it_was(): void
    {
        $this->person->forceFill(['is_active' => false])->save();
        $this->person->employeeProfile()->first()->update(['left_on' => '2026-12-31', 'company_id' => null]);

        // A new number needs a company to draw it from.
        $this->raise($this->hr, ['kind' => 'rehire', 'effective_on' => '2027-04-10', 'company_id' => null, 'new_employee_no' => '1']);
        $movement = EmployeeMovement::query()->sole();

        $this->decide($this->secondHr, $movement)->assertSessionHas('hr_error', 'Place Sami Staff in a company so a new employee number can be issued.');
        $this->assertSame(EmployeeMovement::PENDING, $movement->fresh()->status);
        $this->assertFalse($this->person->fresh()->is_active);
        $this->assertSame('2026-12-31', $this->person->employeeProfile()->first()->left_on->toDateString());
    }

    public function test_hr_defines_extra_fields_and_a_person_is_shown_only_those_of_their_country_and_company(): void
    {
        $field = fn (User $user, array $data) => $this->actingAsStaff($user)->post(route('hr.custom-fields.store'), ['type' => 'text', ...$data]);

        $field($this->person, ['label' => 'Emirates ID'])->assertForbidden();
        $field($this->hr, ['label' => 'Emirates ID', 'country' => 'ae', 'is_sensitive' => '1', 'is_required' => '1'])
            ->assertRedirect(route('hr.organisation.index').'#custom-fields')->assertSessionHas('hr_status', 'Emirates ID is added.');
        $field($this->hr, ['label' => 'PF/UAN', 'country' => 'IN']);
        $field($this->hr, ['label' => 'Shirt size', 'type' => 'choice', 'options' => "S\nM\n\nL\n"]);
        $field($this->hr, ['label' => 'Emirates ID'])->assertSessionHas('hr_error', 'There is already a field with the key "emirates_id". Use another label or key.');
        $field($this->hr, ['label' => 'Blood group', 'type' => 'choice'])->assertSessionHas('hr_error', 'List the choices for this field, one on each line.');
        $field($this->hr, ['label' => 'Tax number', 'country' => 'UAE'])->assertSessionHasErrors('country');

        $otherCompany = HrCompany::factory()->create(['name' => 'Westwind India', 'country' => 'IN']);
        $field($this->hr, ['label' => 'Gratuity scheme', 'company_id' => $otherCompany->id]);

        $emiratesId = HrCustomField::query()->where('key', 'emirates_id')->sole();
        $shirt = HrCustomField::query()->where('key', 'shirt_size')->sole();
        $this->assertSame(['AE', true, true], [$emiratesId->country, $emiratesId->is_sensitive, $emiratesId->is_required]);
        $this->assertSame(['S', 'M', 'L'], $shirt->options);
        $this->assertSame('IN', HrCustomField::query()->where('key', 'pf_uan')->sole()->country);

        $this->actingAsStaff($this->hr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('Extra staff file fields (4)')->assertSee('Emirates ID')->assertSee('SNILS')->assertSee('CPF');

        // Sami is in the UAE company: the UAE field and the group-wide one apply, India's do not.
        $this->assertSame(['Emirates ID', 'Shirt size'], app(CustomFields::class)->fieldsFor($this->person)->pluck('label')->all());
        $this->assertSame(['Shirt size'], app(CustomFields::class)->fieldsFor($this->other)->pluck('label')->all());

        $save = fn (User $user, array $values) => $this->actingAsStaff($user)->put(route('hr.people.custom-values', $this->person), ['values' => $values]);
        $pfUan = HrCustomField::query()->where('key', 'pf_uan')->sole();

        $save($this->person, [$emiratesId->id => '784-1990-1234567-1'])->assertForbidden();
        $save($this->hr, [$emiratesId->id => '', $shirt->id => 'M'])->assertSessionHas('hr_error', 'Emirates ID is required.');
        $save($this->hr, [$emiratesId->id => '784-1990-1234567-1', $shirt->id => 'XXL'])->assertSessionHas('hr_error', 'Choose one of the listed values for Shirt size.');
        $this->assertSame(0, EmployeeCustomValue::query()->count());

        $save($this->hr, [$emiratesId->id => '784-1990-1234567-1', $shirt->id => 'M', $pfUan->id => 'UAN-1'])
            ->assertRedirect(route('hr.people.file', $this->person).'#more-details')->assertSessionHas('hr_status');
        $this->assertSame(2, EmployeeCustomValue::query()->count());
        $this->assertSame('784-1990-1234567-1', EmployeeCustomValue::query()->where('field_id', $emiratesId->id)->sole()->value);
        $this->assertStringNotContainsString('784-1990', (string) DB::table('employee_custom_values')->pluck('value')->implode(' '));
        $this->assertStringNotContainsString('784-1990', (string) AuditLog::query()->get()->toJson());

        // HR and the person see the private field; their manager sees only the other one.
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('784-1990-1234567-1')->assertSee('Change these details')->assertDontSee('PF/UAN');
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('784-1990-1234567-1')->assertSee('Shirt size')->assertDontSee('Change these details');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Shirt size')->assertDontSee('Emirates ID')->assertDontSee('784-1990');

        // A field taken out of use is no longer shown.
        $this->actingAsStaff($this->hr)->put(route('hr.custom-fields.update', $shirt), ['label' => 'T-shirt size', 'type' => 'choice', 'options' => "S\nM\nL", 'is_active' => '0'])->assertSessionHas('hr_status', 'T-shirt size is saved.');
        $this->assertSame('shirt_size', $shirt->fresh()->key);
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertDontSee('More details');
    }

    public function test_a_change_request_reaches_the_file_only_when_someone_else_in_hr_approves_it(): void
    {
        $ask = fn (User $user, User $about, array $data) => $this->actingAsStaff($user)->post(route('hr.people.change-requests.store', $about), $data);
        $decide = fn (User $user, EmployeeChangeRequest $request, string $action, ?string $note = null) => $this->actingAsStaff($user)
            ->put(route('hr.change-requests.decide', $request), ['action' => $action, 'note' => $note]);
        $bank = ['kind' => 'bank', 'bank_name' => 'Emirates NBD', 'bank_account' => 'AE070331234567890123456'];

        $ask($this->other, $this->person, $bank)->assertForbidden();
        $ask($this->hr, $this->person, $bank)->assertForbidden();
        $ask($this->person, $this->person, ['kind' => 'bank', 'bank_name' => 'Emirates NBD'])->assertSessionHasErrors('bank_account');
        $ask($this->person, $this->person, ['kind' => 'salary'])->assertSessionHasErrors('kind');

        $ask($this->person, $this->person, $bank)->assertRedirect(route('hr.people.file', $this->person).'#change-requests')->assertSessionHas('hr_status');
        $request = EmployeeChangeRequest::query()->sole();

        // Stored encrypted, and not on the file yet.
        $this->assertStringNotContainsString('AE0703', (string) DB::table('employee_change_requests')->value('proposal'));
        $this->assertSame($bank['bank_account'], $request->proposed()['bank_account']);
        $this->assertNull($this->person->employeeProfile()->first()->bank_account);
        $this->assertStringNotContainsString('AE0703', (string) AuditLog::query()->get()->toJson());

        $notice = $this->hr->unreadNotifications()->sole()->data;
        $this->assertSame([HrNotice::CHANGE_REQUESTED, 'Sami Staff asks to change their bank details'], [$notice['kind'], $notice['title']]);
        $this->assertStringNotContainsString('AE0703', $notice['body']);

        $ask($this->person, $this->person, [...$bank, 'bank_name' => 'Mashreq'])->assertSessionHas('hr_error', 'You already have a request like this waiting for HR. Withdraw it first to send a new one.');
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Waiting for HR')->assertSee('Withdraw request');

        // The person cannot approve their own, and neither can another member of staff.
        $decide($this->person, $request, 'approve')->assertForbidden();
        $decide($this->other, $request, 'approve')->assertForbidden();
        $decide($this->other, $request, 'withdraw')->assertForbidden();
        $decide($this->hr, $request, 'decline')->assertSessionHasErrors('note');
        $this->assertNull($this->person->employeeProfile()->first()->bank_account);

        $this->actingAsStaff($this->hr)->get(route('hr.movements.index'))->assertOk()
            ->assertSee('Changes people asked for (1)')->assertSee('AE070331234567890123456')->assertSee('Approve and update the file');

        $decide($this->hr, $request, 'approve')->assertRedirect(route('hr.movements.index').'#change-requests')->assertSessionHas('hr_status', 'Sami Staff\'s file is updated.');
        $profile = $this->person->employeeProfile()->first();
        $this->assertSame(['Emirates NBD', $bank['bank_account']], [$profile->bank_name, $profile->bank_account]);
        $this->assertSame([EmployeeChangeRequest::APPROVED, $this->hr->id], [$request->fresh()->status, $request->fresh()->decided_by]);
        $decided = $this->person->unreadNotifications()->sole()->data;
        $this->assertSame([HrNotice::CHANGE_DECIDED, 'Your change to bank details is approved'], [$decided['kind'], $decided['title']]);
        $decide($this->secondHr, $request, 'decline', 'Too late')->assertSessionHas('hr_error', 'This request is already approved.');

        // Personal details: declined with a note, nothing changes; the person withdraws another.
        $ask($this->person, $this->person, ['kind' => 'personal', 'marital_status' => 'married', 'nationality' => 'Jordanian']);
        $personal = EmployeeChangeRequest::query()->where('kind', 'personal')->sole();
        $this->assertSame(['marital_status' => 'married', 'nationality' => 'Jordanian'], $personal->proposed());
        $decide($this->secondHr, $personal, 'decline', 'Send the marriage certificate first')->assertSessionHas('hr_status');
        $this->assertNull($this->person->employeeProfile()->first()->marital_status);
        $this->assertSame('Send the marriage certificate first', $this->person->unreadNotifications()->get()->firstWhere('data.title', 'Your change to personal and contact details is declined')->data['body']);

        $ask($this->person, $this->person, ['kind' => 'personal', 'nationality' => 'Jordanian']);
        $again = EmployeeChangeRequest::query()->where('status', EmployeeChangeRequest::PENDING)->sole();
        $decide($this->person, $again, 'withdraw')->assertSessionHas('hr_status', 'Your request is withdrawn.');
        $decide($this->hr, $again, 'approve')->assertSessionHas('hr_error', 'This request is already withdrawn.');
        $this->assertNull($this->person->employeeProfile()->first()->nationality);

        $ask($this->person, $this->person, ['kind' => 'personal'])->assertSessionHas('hr_error', 'Nothing is different from what your file already holds.');
    }

    public function test_someone_in_hr_never_approves_their_own_change_request_and_a_dependant_is_added_on_approval(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.people.change-requests.store', $this->hr), ['kind' => 'dependant', 'action' => 'add', 'name' => 'Lina', 'relation' => 'child', 'is_nominee' => '1'])
            ->assertSessionHas('hr_status');
        $request = EmployeeChangeRequest::query()->sole();

        $this->assertSame(0, $this->hr->unreadNotifications()->count());
        $this->assertSame(HrNotice::CHANGE_REQUESTED, $this->secondHr->unreadNotifications()->sole()->data['kind']);
        $this->actingAsStaff($this->hr)->get(route('hr.movements.index'))->assertOk()->assertSee('This is your own request')->assertDontSee('Approve and update the file');

        $this->actingAsStaff($this->hr)->put(route('hr.change-requests.decide', $request), ['action' => 'approve'])
            ->assertSessionHas('hr_error', 'This is your own request, so someone else in HR, or an administrator, decides it.');
        $this->assertSame(0, EmployeeDependant::query()->count());

        $this->actingAsStaff($this->secondHr)->put(route('hr.change-requests.decide', $request), ['action' => 'approve'])->assertSessionHas('hr_status');
        $dependant = EmployeeDependant::query()->sole();
        $this->assertSame([$this->hr->id, 'Lina', 'child', true], [$dependant->user_id, $dependant->name, $dependant->relation, $dependant->is_nominee]);

        // Only one's own dependant can be changed or removed.
        $this->actingAsStaff($this->person)->post(route('hr.people.change-requests.store', $this->person), ['kind' => 'dependant', 'action' => 'remove', 'dependant_id' => $dependant->id])
            ->assertSessionHas('hr_error', 'Choose one of your own dependants.');
    }

    /**
     * One recorded change, compared key by key: MySQL stores JSON with its keys reordered.
     *
     * @param  array<string, mixed>  $change
     */
    private function assertChange(mixed $from, mixed $to, array $change): void
    {
        $this->assertSame(['from', 'to'], collect(array_keys($change))->sort()->values()->all());
        $this->assertSame($from, $change['from']);
        $this->assertSame($to, $change['to']);
    }
}
