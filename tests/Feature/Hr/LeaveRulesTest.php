<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\CompOff;
use App\Hr\LeaveStatus;
use App\Hr\WorkingCalendar;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCompOffCredit;
use App\Models\HrCompOffUse;
use App\Models\HrHoliday;
use App\Models\HrLeaveType;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Leave by country: kinds of leave HR enters as data, counting by the company's working week and confirmed public
 * holidays, the limits checked when leave is asked for, comp-off credit, carried-forward leave that waits for
 * approval, and the supporting document of a request.
 */
class LeaveRulesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 2 February 2027, mid-morning in Dubai. Monday 8 February starts a plain working week.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    /** @param  array<string, mixed>  $changes */
    private function ask(User $user, array $changes = []): TestResponse
    {
        return $this->actingAsStaff($user->fresh())->post(route('hr.leave.store'), [
            'type' => 'annual', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-12', ...$changes,
        ]);
    }

    /** @param  array<string, mixed>  $changes */
    private function addType(User $user, array $changes = []): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.leave-rules.types.store'), [
            'key' => 'paternity', 'label' => 'Paternity leave', 'counting' => 'inherit', 'paid' => 'full',
            'half_day_allowed' => 1, 'is_active' => 1, 'status' => 'draft', ...$changes,
        ]);
    }

    /** @param  array<string, mixed>  $profile */
    private function place(User $user, HrCompany $company, array $profile = []): void
    {
        EmployeeProfile::factory()->create(['user_id' => $user->id, 'company_id' => $company->id, ...$profile]);
    }

    private function days(User $user): float
    {
        return LeaveRequest::query()->where('user_id', $user->id)->latest('id')->firstOrFail()->days;
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('certificate.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    public function test_the_leave_rules_page_is_for_hr_and_the_main_page_shows_comp_off_to_everyone(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.leave-rules.index'))->assertForbidden();

        $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))
            ->assertOk()
            ->assertSee('Leave rules')
            ->assertSee('Kinds of leave by country')
            ->assertSee('Public holidays by country')
            ->assertSee('Refuse leave beyond the balance')
            ->assertSee('Carry-forward needs approval')
            ->assertSee('Comp-off credit waiting')
            ->assertSee('Carried-forward leave waiting');

        $this->actingAsStaff($this->person)->get(route('hr.index'))
            ->assertOk()
            ->assertSee('My comp off')
            ->assertSee('Ask for comp-off credit')
            ->assertSee('Monday to Friday, less the public holidays on the office calendar')
            ->assertDontSee('Leave rules');

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertSee('Leave rules')->assertSee('My comp off');
    }

    public function test_the_default_kinds_of_leave_are_listed_and_one_can_be_changed_from_the_list(): void
    {
        $page = $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('Leave everyone can ask for (6)');

        foreach (['Annual leave', 'Sick leave', 'Comp off', 'Unpaid leave', 'Maternity or parental leave', 'Other leave'] as $label) {
            $page->assertSee('<strong>'.$label.'</strong>', false);
        }

        $this->get(route('hr.leave-rules.index', ['change' => 'sick']))->assertOk()
            ->assertSee('Change Sick leave')
            ->assertSee('value="sick"', false)
            ->assertSee('Save Sick leave');
        $this->get(route('hr.leave-rules.index', ['change' => 'nonsense']))->assertOk()->assertSee('Add a kind of leave');

        $this->addType($this->hr, ['key' => 'other', 'label' => 'Special leave', 'country' => null, 'status' => HrLeaveType::CONFIRMED]);
        $this->get(route('hr.leave-rules.index'))->assertOk()
            ->assertSee('Leave everyone can ask for (6)')
            ->assertSee('<strong>Special leave</strong>', false)
            ->assertDontSee('<strong>Other leave</strong>', false);
    }

    public function test_hr_enters_a_kind_of_leave_and_staff_are_offered_it_only_once_confirmed_and_only_in_its_country(): void
    {
        $india = HrCompany::factory()->create(['name' => 'Westwind India', 'country' => 'IN']);
        $this->place($this->person, $india);

        $this->addType($this->person)->assertForbidden();
        $this->addType($this->hr, ['key' => 'Bad Key'])->assertSessionHasErrors('key');
        $this->addType($this->hr, ['country' => 'in', 'allowance_days' => 5])->assertSessionHas('hr_status');

        $type = HrLeaveType::query()->sole();
        $this->assertSame(['paternity', 'IN', 'draft'], [$type->key, $type->country, $type->status]);
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_leave_type_added')->count());
        $this->addType($this->hr, ['country' => 'IN'])->assertSessionHas('hr_error');

        // A draft is not on the form and cannot be asked for.
        $this->actingAsStaff($this->person->fresh())->get(route('hr.index'))->assertDontSee('Paternity leave');
        $this->ask($this->person, ['type' => 'paternity'])->assertSessionHas('hr_error', 'That kind of leave is not open to you. Choose one from the list.');

        $this->actingAsStaff($this->person)->put(route('hr.leave-rules.types.update', $type), ['label' => 'Paternity leave', 'counting' => 'inherit', 'paid' => 'full', 'status' => 'confirmed'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.leave-rules.types.update', $type), [
            'label' => 'Paternity leave', 'country' => 'IN', 'counting' => 'inherit', 'paid' => 'full', 'allowance_days' => 5,
            'half_day_allowed' => 1, 'is_active' => 1, 'status' => 'confirmed',
        ])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->person->fresh())->get(route('hr.index'))->assertSee('Paternity leave');
        $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('Change Paternity leave (IN)')->assertSee('Kinds of leave by country (1)');
        $this->ask($this->person, ['type' => 'paternity', 'ends_on' => '2027-02-09'])->assertSessionHas('hr_status');

        $request = LeaveRequest::query()->sole();
        $this->assertSame('paternity', $request->type->value);
        $this->assertSame('Paternity leave', $request->type->label());
        $this->assertSame(2.0, $request->days);
        $this->assertSame(['allowance' => 5.0, 'waiting' => 2.0], array_intersect_key(app(LeaveDesk::class)->balance($this->person->fresh(), 2027)['paternity'], ['allowance' => 1, 'waiting' => 1]));
        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertSee('Paternity leave');

        // Someone in another country, or in no company, is not offered it.
        $this->actingAsStaff($this->other)->get(route('hr.index'))->assertDontSee('Paternity leave');
        $this->ask($this->other, ['type' => 'paternity'])->assertSessionHas('hr_error');
    }

    public function test_a_row_with_a_built_in_key_changes_that_kind_for_its_country_only(): void
    {
        $india = HrCompany::factory()->create(['country' => 'IN']);
        $this->place($this->person, $india);
        HrLeaveType::factory()->forCountry('IN')->create(['key' => 'annual', 'label' => 'Privilege leave', 'allowance_days' => 18, 'needs_balance' => true]);
        HrLeaveType::factory()->forCountry('IN')->draft()->create(['key' => 'sick', 'label' => 'Draft sick leave', 'allowance_days' => 3]);

        $desk = app(LeaveDesk::class);
        $inIndia = $desk->balance($this->person->fresh(), 2027);
        $this->assertSame(['Privilege leave', 18.0], [$inIndia['annual']['label'], $inIndia['annual']['allowance']]);
        $this->assertSame(['Sick leave', 15.0], [$inIndia['sick']['label'], $inIndia['sick']['allowance']]);

        $elsewhere = $desk->balance($this->other->fresh(), 2027);
        $this->assertSame(['Annual leave', 25.0], [$elsewhere['annual']['label'], $elsewhere['annual']['allowance']]);
        $this->assertSame(['annual', 'sick'], array_keys($elsewhere));
    }

    public function test_days_are_counted_by_the_working_week_and_counting_of_the_persons_company(): void
    {
        $sunThu = User::factory()->role(Role::Employee)->create();
        $monSat = User::factory()->role(Role::Employee)->create();
        $calendar = User::factory()->role(Role::Employee)->create();
        $this->place($sunThu, HrCompany::factory()->create(['country' => 'SA', 'work_pattern' => 'sun_thu']));
        $this->place($monSat, HrCompany::factory()->create(['country' => 'IN', 'work_pattern' => 'mon_sat']));
        $this->place($calendar, HrCompany::factory()->create(['country' => 'EG', 'leave_counting' => 'calendar']));

        // Sunday 7 to Saturday 13 February 2027: a whole week.
        $week = ['starts_on' => '2027-02-07', 'ends_on' => '2027-02-13'];

        $this->ask($sunThu, $week)->assertSessionHas('hr_status');
        $this->assertSame(5.0, $this->days($sunThu));
        $this->ask($monSat, $week)->assertSessionHas('hr_status');
        $this->assertSame(6.0, $this->days($monSat));
        $this->ask($calendar, $week)->assertSessionHas('hr_status');
        $this->assertSame(7.0, $this->days($calendar));
        $this->ask($this->other, $week)->assertSessionHas('hr_status');
        $this->assertSame(5.0, $this->days($this->other));

        // Friday is a day off in a Sunday to Thursday week, and Sunday is a working day.
        $this->ask($sunThu, ['starts_on' => '2027-02-19', 'ends_on' => '2027-02-20'])->assertSessionHas('hr_error', 'Those dates have no working days: they fall on a weekend or a public holiday.');
        $this->ask($sunThu, ['starts_on' => '2027-02-21', 'ends_on' => '2027-02-21'])->assertSessionHas('hr_status');
        $this->assertSame(1.0, $this->days($sunThu));

        // A kind of leave counted in calendar days is so whatever the company says.
        HrLeaveType::factory()->create(['key' => 'maternity', 'label' => 'Maternity leave', 'counting' => 'calendar']);
        $this->ask($monSat, ['type' => 'maternity', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-14'])->assertSessionHas('hr_status');
        $this->assertSame(14.0, $this->days($monSat));
    }

    public function test_only_confirmed_holidays_of_the_companys_country_are_left_out(): void
    {
        // Starts from an empty list: the UAE holidays that ship with the app would otherwise be counted here too.
        HrHoliday::query()->delete();
        $this->place($this->person, HrCompany::factory()->create(['country' => 'AE']));
        $india = User::factory()->role(Role::Employee)->create();
        $this->place($india, HrCompany::factory()->create(['country' => 'IN']));
        app(WorkingCalendar::class)->saveHolidays([['date' => '2027-02-09', 'name' => 'Office calendar holiday']], $this->hr);

        $paste = fn (User $user, string $lines): TestResponse => $this->actingAsStaff($user)->post(route('hr.leave-rules.holidays.store'), ['country' => 'ae', 'holidays' => $lines]);
        $paste($this->person, '2027-02-10 Test holiday')->assertForbidden();
        $paste($this->hr, "2027-02-10 Test holiday\nnot a date")->assertSessionHas('hr_error');
        $this->assertSame(0, HrHoliday::query()->count());
        $paste($this->hr, "2027-02-10 Test holiday\n\n2027-02-11, Second holiday")->assertSessionHas('hr_status');
        $this->assertSame(['Test holiday', 'Second holiday'], HrHoliday::query()->where('country', 'AE')->where('status', 'draft')->orderBy('date')->pluck('name')->all());

        // Drafts do not count yet, and the office calendar's holiday is not this person's.
        $this->ask($this->person)->assertSessionHas('hr_status');
        $this->assertSame(5.0, $this->days($this->person));
        LeaveRequest::query()->delete();

        $confirm = ['country' => 'AE', 'year' => 2027];
        $this->actingAsStaff($this->person)->put(route('hr.leave-rules.holidays.confirm'), $confirm)->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.leave-rules.holidays.confirm'), $confirm)->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('Test holiday')->assertSee('AE 2027');

        $this->ask($this->person)->assertSessionHas('hr_status');
        $this->assertSame(3.0, $this->days($this->person));

        // Another country's people are not touched, and someone with no company keeps the office calendar.
        $this->ask($india)->assertSessionHas('hr_status');
        $this->assertSame(5.0, $this->days($india));
        $this->ask($this->other)->assertSessionHas('hr_status');
        $this->assertSame(4.0, $this->days($this->other));

        $holiday = HrHoliday::query()->whereDate('date', '2027-02-11')->sole();
        $this->actingAsStaff($this->person)->delete(route('hr.leave-rules.holidays.destroy', $holiday))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.leave-rules.holidays.destroy', $holiday))->assertSessionHas('hr_status');
        $this->assertSame(1, HrHoliday::query()->count());
    }

    public function test_each_limit_of_a_kind_of_leave_refuses_with_its_reason(): void
    {
        HrLeaveType::factory()->create(['key' => 'maternity', 'label' => 'Maternity leave', 'gender' => 'female', 'min_service_months' => 12, 'max_days' => 3, 'half_day_allowed' => false]);
        $profile = EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'gender' => 'male', 'joined_on' => '2026-06-01']);
        $ask = fn (array $changes = []): TestResponse => $this->ask($this->person, ['type' => 'maternity', 'ends_on' => '2027-02-09', ...$changes]);

        $ask(['ends_on' => '2027-02-08', 'half_day' => 1])->assertSessionHas('hr_error', 'Maternity leave cannot be taken as a half day.');
        $ask(['ends_on' => '2027-02-11'])->assertSessionHas('hr_error', 'Maternity leave is limited to 3 days in one request, and these dates come to 4 days.');
        $ask()->assertSessionHas('hr_error', 'Maternity leave is for female staff. If your file is wrong or incomplete, ask HR to correct it.');

        $profile->update(['gender' => 'female']);
        $ask()->assertSessionHas('hr_error', 'Maternity leave is open after 12 months of service: for you, from 1 Jun 2027.');

        $profile->update(['joined_on' => null]);
        $ask()->assertSessionHas('hr_error', 'Maternity leave needs 12 months of service, and your joining date is not on your file. Ask HR to add it.');
        $this->assertSame(0, LeaveRequest::query()->count());

        $profile->update(['joined_on' => '2026-02-01']);
        $ask()->assertSessionHas('hr_status');
        $this->assertSame('maternity', LeaveRequest::query()->sole()->type->value);
    }

    public function test_leave_beyond_the_balance_is_refused_only_when_hr_switches_that_on(): void
    {
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'annual_leave_days' => 4]);
        $save = fn (User $user, array $switches): TestResponse => $this->actingAsStaff($user)->put(route('hr.leave-rules.settings'), $switches);

        // Off by default: the request is sent and whoever decides it sees the shortfall.
        $this->ask($this->person)->assertSessionHas('hr_status');
        LeaveRequest::query()->delete();

        $save($this->person, ['refuse_beyond_balance' => 1])->assertForbidden();
        $save($this->hr, ['refuse_beyond_balance' => 1])->assertSessionHas('hr_status');
        $this->assertSame(['refuse_beyond_balance' => true, 'carry_needs_approval' => false], app(LeaveDesk::class)->rules());

        $this->ask($this->person)->assertSessionHas('hr_error', 'You have 4 days of annual leave to use in 2027, and this request needs 5 days.');
        $this->ask($this->person, ['ends_on' => '2027-02-10'])->assertSessionHas('hr_status');
        // Days already waiting are not there to ask for twice.
        $this->ask($this->person, ['starts_on' => '2027-03-01', 'ends_on' => '2027-03-02'])->assertSessionHas('hr_error', 'You have 1 day of annual leave to use in 2027, and this request needs 2 days.');
        // Kinds with no balance are not held back.
        $this->ask($this->person, ['type' => 'unpaid', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-12'])->assertSessionHas('hr_status');

        // Saving the allowances leaves the switch as it is.
        $this->actingAsStaff($this->hr)->put(route('hr.allowances.update'), ['annual' => 25, 'sick' => 15])->assertSessionHas('hr_status');
        $this->assertTrue(app(LeaveDesk::class)->rules()['refuse_beyond_balance']);
    }

    public function test_comp_off_credit_is_asked_for_and_decided_by_the_manager_or_hr_never_the_person(): void
    {
        $credit = fn (User $user, array $changes = []): TestResponse => $this->actingAsStaff($user)->post(route('hr.comp-off.store'), [
            'worked_on' => '2027-01-30', 'reason' => 'Month-end shipment', ...$changes,
        ]);

        $credit($this->person, ['worked_on' => '2027-02-03'])->assertSessionHas('hr_error', 'Wednesday 3 Feb 2027 is a normal working day for you. Comp-off credit is for work on a weekend day or a public holiday.');
        $credit($this->person, ['reason' => ''])->assertSessionHasErrors('reason');
        $credit($this->person, ['worked_on' => '2026-10-24'])->assertSessionHas('hr_error');
        $this->assertSame(0, HrCompOffCredit::query()->count());

        // Saturday 30 January, already worked, and Saturday 6 February, still to come.
        $credit($this->person)->assertRedirect(route('hr.index').'#comp-off')->assertSessionHas('hr_status');
        $credit($this->person)->assertSessionHas('hr_error', 'You already asked for comp-off credit for 30 Jan 2027.');
        $credit($this->person, ['worked_on' => '2027-02-06', 'half_day' => 1])->assertSessionHas('hr_status');

        [$first, $second] = HrCompOffCredit::query()->orderBy('worked_on')->get()->all();
        $this->assertSame([1.0, 'pending', '2027-04-30'], [$first->days, $first->status, $first->expires_on->toDateString()]);
        $this->assertSame([0.5, '2027-05-06'], [$second->days, $second->expires_on->toDateString()]);
        $this->assertSame(HrNotice::COMP_OFF_REQUESTED, $this->manager->unreadNotifications()->first()->data['kind']);
        $this->assertSame(0.0, app(CompOff::class)->available($this->person));

        $decide = fn (User $user, HrCompOffCredit $credit, array $input): TestResponse => $this->actingAsStaff($user)->put(route('hr.comp-off.decide', $credit), $input);
        $decide($this->person, $first, ['decision' => 'approve'])->assertSessionHas('hr_error', 'Only the person\'s manager or HR decides comp-off credit.');
        $decide($this->other, $first, ['decision' => 'approve'])->assertSessionHas('hr_error');
        $decide($this->manager, $second, ['decision' => 'decline'])->assertSessionHasErrors('note');
        $this->assertSame(2, HrCompOffCredit::query()->where('status', 'pending')->count());

        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertSee('Comp-off credit waiting for your decision (2)')->assertSee('Month-end shipment');
        $this->actingAsStaff($this->other)->get(route('hr.index'))->assertOk()->assertDontSee('Month-end shipment');
        $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('Comp-off credit waiting (2)')->assertSee('Sami Staff');

        $decide($this->manager, $first, ['decision' => 'approve'])->assertSessionHas('hr_status');
        $decide($this->hr, $second, ['decision' => 'decline', 'note' => 'Not agreed beforehand', 'from' => 'rules'])->assertRedirect(route('hr.leave-rules.index').'#comp-off');
        $decide($this->hr, $first, ['decision' => 'approve'])->assertSessionHas('hr_error', 'This credit was already approved.');

        $this->assertSame(['approved', 'declined'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(1.0, app(CompOff::class)->available($this->person));
        $this->assertSame(2, $this->person->unreadNotifications()->get()->where('data.kind', HrNotice::COMP_OFF_DECIDED)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_comp_off_approved')->count());

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('The earliest expires on 30 Apr 2027')->assertSee('Not agreed beforehand');
    }

    public function test_comp_off_leave_draws_on_unexpired_credit_oldest_first_and_is_refused_without_enough(): void
    {
        $compOff = ['type' => 'comp_off', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-08'];
        $this->ask($this->person, $compOff)->assertSessionHas('hr_error');
        $this->assertSame(0, LeaveRequest::query()->count());

        // Expired on 31 January; usable until 16 April; usable until 30 April; still waiting for approval.
        $expired = HrCompOffCredit::factory()->approved()->workedOn('2026-10-31')->create(['user_id' => $this->person->id]);
        $older = HrCompOffCredit::factory()->approved()->workedOn('2027-01-16')->create(['user_id' => $this->person->id]);
        $newer = HrCompOffCredit::factory()->approved()->workedOn('2027-01-30')->create(['user_id' => $this->person->id]);
        HrCompOffCredit::factory()->workedOn('2027-01-23')->create(['user_id' => $this->person->id]);
        $this->assertSame('2027-01-31', $expired->expires_on->toDateString());
        $this->assertSame(2.0, app(CompOff::class)->available($this->person));

        $this->ask($this->person, [...$compOff, 'ends_on' => '2027-02-10'])
            ->assertSessionHas('hr_error', 'You have 2 days of comp-off credit you can use on 8 Feb 2027, and this request needs 3 days.');

        $this->ask($this->person, [...$compOff, 'half_day' => 1])->assertSessionHas('hr_status');
        $this->assertSame([[$older->id, 0.5]], HrCompOffUse::query()->get()->map(fn (HrCompOffUse $use): array => [$use->credit_id, $use->days])->all());

        // The next day takes what is left of the older credit before touching the newer one.
        $this->ask($this->person, ['type' => 'comp_off', 'starts_on' => '2027-02-09', 'ends_on' => '2027-02-09'])->assertSessionHas('hr_status');
        $second = LeaveRequest::query()->latest('id')->first();
        $this->assertSame([$older->id => 0.5, $newer->id => 0.5], HrCompOffUse::query()->where('leave_request_id', $second->id)->pluck('days', 'credit_id')->map(fn ($days): float => (float) $days)->all());
        $this->assertSame(0.5, app(CompOff::class)->available($this->person));

        // On 20 April only the newer credit is still alive: half a day of it.
        $late = ['type' => 'comp_off', 'starts_on' => '2027-04-20', 'ends_on' => '2027-04-20'];
        $this->ask($this->person, $late)->assertSessionHas('hr_error', 'You have 0.5 days of comp-off credit you can use on 20 Apr 2027, and this request needs 1 day.');

        // Declined or cancelled leave gives its credit back.
        $this->actingAsStaff($this->manager)->put(route('hr.leave.decide', $second), ['decision' => 'decline', 'note' => 'Busy week'])->assertSessionHas('hr_status');
        $this->assertSame(1.5, app(CompOff::class)->available($this->person));
        $this->actingAsStaff($this->person)->delete(route('hr.leave.cancel', LeaveRequest::query()->oldest('id')->first()))->assertSessionHas('hr_status');
        $this->assertSame(0, HrCompOffUse::query()->count());
        $this->ask($this->person, $late)->assertSessionHas('hr_status');
        $this->assertSame($newer->id, HrCompOffUse::query()->sole()->credit_id);

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Expired')->assertSee('31 Jan 2027');
    }

    public function test_carried_forward_leave_waits_for_hr_when_approval_is_on_and_counts_only_once_approved(): void
    {
        $secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $annual = fn (User $user): array => app(LeaveDesk::class)->balance($user->fresh(), 2027)['annual'];

        $this->actingAsStaff($this->hr)->put(route('hr.allowances.update'), ['annual' => 25, 'sick' => 15, 'policy' => 1, 'carry_max' => 5]);
        $this->actingAsStaff($this->hr)->put(route('hr.leave-rules.settings'), ['carry_needs_approval' => 1])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.leave.carry-forward'))
            ->assertSessionHas('hr_status', 'Unused 2026 leave for 5 people is waiting for approval below. It counts once approved.');

        $this->assertSame(5, LeaveAdjustment::query()->where('kind', 'carry')->where('status', 'pending')->count());
        $this->assertSame([0.0, 25.0], [$annual($this->person)['adjusted'], $annual($this->person)['left']]);
        $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee('Carried-forward leave waiting (5)')->assertSee('Someone else in HR decides your own.');

        $mine = fn (User $user): LeaveAdjustment => LeaveAdjustment::query()->where('user_id', $user->id)->sole();
        $decide = fn (User $actor, User $whose, string $decision): TestResponse => $this->actingAsStaff($actor)->put(route('hr.leave-carry.decide', $mine($whose)), ['decision' => $decision]);

        $decide($this->person, $this->person, 'approve')->assertForbidden();
        $decide($this->manager, $this->person, 'approve')->assertForbidden();
        $decide($this->hr, $this->hr, 'approve')->assertSessionHas('hr_error', 'Someone else in HR decides your own carried-forward leave.');
        $decide($this->hr, $this->person, 'approve')->assertSessionHas('hr_status');
        $this->assertSame([5.0, 30.0], [$annual($this->person)['adjusted'], $annual($this->person)['left']]);
        $decide($this->hr, $this->person, 'approve')->assertSessionHas('hr_error', 'This carried-forward leave is not waiting for approval.');

        $decide($this->hr, $this->manager, 'decline')->assertSessionHas('hr_status');
        $this->assertSame('declined', $mine($this->manager)->status);
        $this->assertSame(0.0, $annual($this->manager)['adjusted']);

        $this->actingAsStaff($this->person)->put(route('hr.leave-carry.decide-all'), ['decision' => 'approve'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.leave-carry.decide-all'), ['decision' => 'approve'])
            ->assertSessionHas('hr_status', 'Carried-forward leave approved for 2 people.');
        $this->assertSame(['pending', 'approved', 'approved'], [$mine($this->hr)->status, $mine($secondHr)->status, $mine($this->other)->status]);
        $decide($secondHr, $this->hr, 'approve')->assertSessionHas('hr_status');
        $this->assertSame(5.0, $annual($this->hr)['adjusted']);
        $this->assertSame(4, AuditLog::query()->where('action', 'leave_carry_approved')->count());

        // Run again: nobody is carried twice, the declined one included.
        $this->actingAsStaff($this->hr)->post(route('hr.leave.carry-forward'))->assertSessionHas('hr_status');
        $this->assertSame(5, LeaveAdjustment::query()->count());
    }

    public function test_a_kind_that_needs_a_document_takes_a_certificate_only_the_person_their_manager_and_hr_can_open(): void
    {
        // With nothing entered, sick leave needs no document.
        $this->ask($this->other, ['type' => 'sick', 'ends_on' => '2027-02-10'])->assertSessionHas('hr_status');

        HrLeaveType::factory()->create(['key' => 'sick', 'label' => 'Sick leave', 'needs_attachment' => true, 'attachment_over_days' => 2]);
        $sick = ['type' => 'sick', 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-17'];

        $this->ask($this->person, $sick)->assertSessionHas('hr_error', 'Sick leave of more than 2 days needs a supporting document, such as a medical certificate. Attach it as a PDF, JPG or PNG.');
        $this->ask($this->person, [...$sick, 'attachment' => UploadedFile::fake()->create('note.exe', 20, 'application/x-msdownload')])->assertSessionHasErrors('attachment');
        $this->assertSame(0, LeaveRequest::query()->where('user_id', $this->person->id)->count());

        // Two days or fewer go without one.
        $this->ask($this->person, ['type' => 'sick', 'starts_on' => '2027-02-08', 'ends_on' => '2027-02-09'])->assertSessionHas('hr_status');

        $this->ask($this->person, [...$sick, 'attachment' => $this->pdf()])->assertSessionHas('hr_status');
        $request = LeaveRequest::query()->where('user_id', $this->person->id)->latest('id')->first();
        $document = Document::query()->sole();
        $this->assertSame($document->id, $request->document_id);
        $this->assertSame(['leave_attachment', 'leave_request', $request->id], [$document->category, $document->documentable_type, (int) $document->documentable_id]);

        foreach ([$this->person, $this->manager, $this->hr] as $reader) {
            $this->actingAsStaff($reader)->get(route('documents.view', $document))->assertOk();
        }
        $this->actingAsStaff($this->other)->get(route('documents.view', $document))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.index'))->assertOk()->assertSee(route('documents.view', $document), false);
    }

    public function test_with_nothing_entered_leave_works_as_before(): void
    {
        $this->ask($this->person, ['ends_on' => '2027-02-15'])->assertSessionHas('hr_status');
        $request = LeaveRequest::query()->sole();

        $this->assertSame([6.0, LeaveStatus::Pending, 'Annual leave'], [$request->days, $request->status, $request->type->label()]);
        $this->assertSame(['annual', 'sick'], array_keys(app(LeaveDesk::class)->balance($this->person->fresh(), 2027)));
        $this->assertSame(['annual', 'sick', 'comp_off', 'unpaid', 'maternity', 'other'], array_keys(app(LeaveDesk::class)->typesFor($this->person->fresh())));
        $this->assertSame('approved', LeaveAdjustment::factory()->create(['user_id' => $this->person->id])->fresh()->status);
    }
}
