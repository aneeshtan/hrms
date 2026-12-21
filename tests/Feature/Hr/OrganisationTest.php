<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\Pay;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmployeeDependant;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Companies, grades and cost centres, and the full staff file with pay, bank details and dependants. */
class OrganisationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 14 April 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    /** @return array<string, mixed> */
    private function companyInput(array $changes = []): array
    {
        return ['name' => 'Westwind Gulf', 'kind' => 'company', 'country' => 'ae', 'city' => 'Dubai', 'currency' => 'aed', 'work_pattern' => 'mon_fri', 'leave_counting' => 'working', 'employee_no_prefix' => 'AE', 'status' => 'draft', ...$changes];
    }

    private function annualAllowance(User $user): float
    {
        return app(LeaveDesk::class)->balance($user->fresh(), 2027)['annual']['allowance'];
    }

    public function test_the_organisation_page_is_for_hr_only_and_lists_what_hr_adds(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.organisation.index'))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.organisation.companies.store'), $this->companyInput())->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.organisation.grades.standard'))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.organisation.cost-centres.store'), ['code' => 'OPS', 'name' => 'Operations'])->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee('Organisation')->assertSee('My file');

        $this->actingAsStaff($this->hr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('No companies yet')->assertSee('Add the standard grades A to K');
        $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->person->id]))->assertOk()->assertSee('Organisation')->assertSee('Open full file');

        $this->actingAsStaff($this->hr)->post(route('hr.organisation.companies.store'), $this->companyInput())
            ->assertRedirect(route('hr.organisation.index').'#companies')->assertSessionHas('hr_status', 'Westwind Gulf is added.');
        $company = HrCompany::query()->sole();
        $this->assertSame(['AE', 'AED', 'draft', true, 1], [$company->country, $company->currency, $company->status, $company->is_active, $company->employee_no_next]);

        // A branch needs the company it belongs to; a country is a two-letter code.
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.companies.store'), $this->companyInput(['name' => 'Abu Dhabi office', 'kind' => 'branch']))
            ->assertSessionHas('hr_error', 'Choose the company this branch belongs to.');
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.companies.store'), $this->companyInput(['country' => 'UAE']))->assertSessionHasErrors('country');
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.companies.store'), $this->companyInput(['name' => 'Abu Dhabi office', 'kind' => 'branch', 'parent_id' => $company->id, 'employee_no_prefix' => '']))
            ->assertSessionHas('hr_status');
        $this->assertSame($company->id, HrCompany::query()->where('kind', 'branch')->sole()->parent_id);

        $this->actingAsStaff($this->hr)->put(route('hr.organisation.companies.update', $company), $this->companyInput(['status' => 'confirmed', 'work_pattern' => 'sun_thu', 'leave_counting' => 'calendar', 'is_active' => 0]))
            ->assertSessionHas('hr_status', 'Westwind Gulf is saved.');
        $company->refresh();
        $this->assertSame(['confirmed', 'sun_thu', 'calendar', false], [$company->status, $company->work_pattern, $company->leave_counting, $company->is_active]);

        $this->actingAsStaff($this->hr)->post(route('hr.organisation.cost-centres.store'), ['code' => 'ops', 'name' => 'Operations', 'gl_code' => '6100', 'company_id' => $company->id])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.cost-centres.store'), ['code' => 'OPS', 'name' => 'Again', 'company_id' => $company->id])
            ->assertSessionHas('hr_error', 'Cost centre OPS already exists there. Use another code.');
        $costCentre = HrCostCentre::query()->sole();
        $this->actingAsStaff($this->hr)->put(route('hr.organisation.cost-centres.update', $costCentre), ['code' => 'OPS', 'name' => 'Operations desk', 'is_active' => 0])->assertSessionHas('hr_status');
        $this->assertSame(['Operations desk', null, false], [$costCentre->refresh()->name, $costCentre->company_id, $costCentre->is_active]);

        $this->actingAsStaff($this->hr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('Companies and branches (2)')->assertSee('Abu Dhabi office')->assertSee('Sunday to Thursday')->assertSee('Calendar days')
            ->assertSee('AE0001')->assertSee('Operations desk')->assertSee('Whole group');

        $this->assertSame(2, AuditLog::query()->where('action', 'hr_company_added')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_company_changed')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_cost_centre_changed')->count());
    }

    public function test_the_standard_grades_are_added_once_and_grades_are_kept_by_hr(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.grades.standard'))
            ->assertRedirect(route('hr.organisation.index').'#grades')->assertSessionHas('hr_status');

        $grades = HrGrade::query()->orderBy('sort_order')->get();
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'], $grades->pluck('code')->all());
        $this->assertSame([1, 1, 1, 1, 1, 2, 2, 3, 3, 3, 3], $grades->pluck('notice_months')->all());
        $this->assertSame([25.0, 25.0, 25.0, 25.0, 25.0, 25.0, 25.0, 25.0, 25.0, 30.0, 30.0], $grades->pluck('annual_leave_days')->all());

        // Only while there are none.
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.grades.standard'))->assertSessionHas('hr_error');
        $this->assertSame(11, HrGrade::query()->count());

        $gradeInput = ['code' => 'l', 'name' => 'Executive', 'position_class_from' => 60, 'position_class_to' => 65, 'band' => 'Leadership', 'career_level' => 'Executive', 'notice_months' => 6, 'annual_leave_days' => 30, 'bonus_months' => 2.5];
        $this->actingAsStaff($this->person)->post(route('hr.organisation.grades.store'), $gradeInput)->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.grades.store'), $gradeInput)->assertSessionHas('hr_status', 'Grade L is added.');
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.grades.store'), $gradeInput)->assertSessionHasErrors('code');
        $this->actingAsStaff($this->hr)->post(route('hr.organisation.grades.store'), [...$gradeInput, 'code' => 'M', 'position_class_to' => 10])->assertSessionHasErrors('position_class_to');

        $grade = HrGrade::query()->where('code', 'L')->sole();
        $this->assertSame([6, 2.5, 12, true], [$grade->notice_months, $grade->bonus_months, $grade->sort_order, $grade->is_active]);

        $this->actingAsStaff($this->hr)->put(route('hr.organisation.grades.update', $grade), [...$gradeInput, 'code' => 'L', 'notice_months' => 3, 'annual_leave_days' => '', 'is_active' => 0])->assertSessionHas('hr_status');
        $this->assertSame([3, null, false], [$grade->refresh()->notice_months, $grade->annual_leave_days, $grade->is_active]);

        $this->actingAsStaff($this->hr)->get(route('hr.organisation.index'))->assertOk()->assertSee('Grades (12)')->assertSee('Executive')->assertDontSee('Add the standard grades A to K');
    }

    public function test_annual_leave_comes_from_the_person_then_the_grade_then_the_company_wide_setting(): void
    {
        $this->assertSame(25.0, $this->annualAllowance($this->person));

        $this->actingAsStaff($this->hr)->put(route('hr.allowances.update'), ['annual' => 22, 'sick' => 15]);
        $this->assertSame(22.0, $this->annualAllowance($this->person));

        $grade = HrGrade::factory()->create(['annual_leave_days' => 30, 'notice_months' => 3]);
        $noFigure = HrGrade::factory()->create(['annual_leave_days' => null]);
        $profile = EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'grade_id' => $noFigure->id]);
        $this->assertSame(22.0, $this->annualAllowance($this->person));

        $profile->update(['grade_id' => $grade->id]);
        $this->assertSame(30.0, $this->annualAllowance($this->person));
        $this->assertSame(22.0, $this->annualAllowance($this->other));

        $profile->update(['annual_leave_days' => 18]);
        $this->assertSame(18.0, $this->annualAllowance($this->person));

        $organisation = app(Organisation::class);
        $this->assertSame(30.0, $organisation->annualLeaveDays($this->person->fresh()));
        $this->assertNull($organisation->annualLeaveDays($this->other));
        $this->assertSame(3, $organisation->noticeMonths($this->person->fresh()));
        $this->assertSame(1, $organisation->noticeMonths($this->other));

        // The person's leave on HR Centre still renders with their grade's allowance.
        $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->person->id]))->assertOk()->assertSee('of 18');
    }

    public function test_placing_a_person_in_a_company_gives_them_its_next_employee_number_once(): void
    {
        $company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'employee_no_prefix' => 'AE', 'employee_no_next' => 7]);
        $branch = HrCompany::factory()->branchOf($company)->create(['name' => 'Abu Dhabi office']);
        $india = HrCompany::factory()->create(['name' => 'Westwind India', 'country' => 'IN', 'currency' => 'INR', 'employee_no_prefix' => 'IN']);
        $draft = HrCompany::factory()->draft()->create(['name' => 'Westwind Kenya', 'country' => 'KE']);
        $grade = HrGrade::factory()->create(['code' => 'F', 'notice_months' => 2]);
        $costCentre = HrCostCentre::factory()->create(['code' => 'OPS']);
        $place = fn (User $actor, User $member, array $data) => $this->actingAsStaff($actor)->put(route('hr.people.file.organisation', $member), ['employment_type' => 'employee', ...$data]);

        $place($this->manager, $this->person, ['company_id' => $company->id])->assertForbidden();
        $place($this->person, $this->person, ['company_id' => $company->id])->assertForbidden();
        $place($this->hr, $this->person, ['company_id' => $draft->id])->assertSessionHas('hr_error', 'Westwind Kenya is still a draft. Confirm it on Organisation before placing people in it.');
        $place($this->hr, $this->person, ['company_id' => $company->id, 'dotted_line_id' => $this->person->id])->assertSessionHas('hr_error');
        $place($this->hr, $this->person, ['company_id' => $company->id, 'employment_type' => 'director'])->assertSessionHasErrors('employment_type');
        $this->assertNull(EmployeeProfile::query()->where('user_id', $this->person->id)->value('employee_no'));
        $this->assertSame(7, $company->fresh()->employee_no_next);

        $place($this->hr, $this->person, [
            'company_id' => $company->id, 'grade_id' => $grade->id, 'cost_centre_id' => $costCentre->id, 'designation' => 'Senior sales executive',
            'dotted_line_id' => $this->other->id, 'hr_partner_id' => $this->hr->id,
        ])->assertRedirect(route('hr.people.file', $this->person).'#organisation')
            ->assertSessionHas('hr_status', 'Sami Staff\'s place in the organisation is saved. Their employee number is AE0007.');

        $profile = EmployeeProfile::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['AE0007', $company->id, $grade->id, $costCentre->id, 'Senior sales executive', 'employee', $this->other->id, $this->hr->id], [
            $profile->employee_no, $profile->company_id, $profile->grade_id, $profile->cost_centre_id, $profile->designation, $profile->employment_type, $profile->dotted_line_id, $profile->hr_partner_id,
        ]);
        $this->assertSame(8, $company->fresh()->employee_no_next);
        $this->assertSame('AE0007', AuditLog::query()->where('action', 'employee_organisation_saved')->sole()->after['employee_no']);

        // A number is given once: saving again, or moving company, keeps it.
        $place($this->hr, $this->person, ['company_id' => $india->id, 'grade_id' => $grade->id]);
        $this->assertSame('AE0007', $profile->refresh()->employee_no);
        $this->assertSame($india->id, $profile->company_id);
        $this->assertNull($profile->cost_centre_id);
        $this->assertSame([8, 1], [$company->fresh()->employee_no_next, $india->fresh()->employee_no_next]);

        // A branch with no prefix draws from its company's run, and a number already on a file is skipped.
        EmployeeProfile::factory()->create(['user_id' => $this->manager->id, 'employee_no' => 'AE0008']);
        $place($this->hr, $this->other, ['company_id' => $branch->id]);
        $this->assertSame('AE0009', EmployeeProfile::query()->where('user_id', $this->other->id)->value('employee_no'));
        $this->assertSame(10, $company->fresh()->employee_no_next);

        // Someone who already has a number keeps it.
        $place($this->hr, $this->manager, ['company_id' => $india->id]);
        $this->assertSame('AE0008', EmployeeProfile::query()->where('user_id', $this->manager->id)->value('employee_no'));

        $organisation = app(Organisation::class);
        $this->assertSame('IN0001', $organisation->nextEmployeeNo($india));
        $this->assertSame('IN0002', $organisation->nextEmployeeNo($india->fresh()));
        $this->assertSame(3, $india->fresh()->employee_no_next);
    }

    public function test_hr_records_pay_and_only_hr_and_the_person_see_it(): void
    {
        $company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'currency' => 'AED']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $company->id, 'designation' => 'Sales executive']);
        $record = fn (User $actor, User $member, array $data) => $this->actingAsStaff($actor)->post(route('hr.people.pay.store', $member), ['currency' => 'AED', 'reason' => 'Joining', ...$data]);

        $record($this->manager, $this->person, ['effective_on' => '2026-01-01', 'basic' => 9000])->assertForbidden();
        $record($this->person, $this->person, ['effective_on' => '2026-01-01', 'basic' => 99000])->assertForbidden();
        $record($this->hr, $this->person, ['effective_on' => '2026-01-01', 'basic' => -5])->assertSessionHasErrors('basic');
        $record($this->hr, $this->person, ['effective_on' => '2026-01-01', 'basic' => 9000, 'reason' => ''])->assertSessionHasErrors('reason');
        $record($this->hr, $this->hr, ['effective_on' => '2026-01-01', 'basic' => 99000])->assertSessionHas('hr_error', 'Ask for a change to your own pay on My file. Your manager approves it.');
        $this->assertSame(0, EmployeePay::query()->count());

        $record($this->hr, $this->person, ['effective_on' => '2026-01-01', 'basic' => 9000, 'housing' => 3000, 'transport' => 500.5])
            ->assertRedirect(route('hr.people.file', $this->person).'#pay')->assertSessionHas('hr_status', 'Sami Staff\'s pay from 1 Jan 2026 is recorded.');
        $record($this->hr, $this->person, ['effective_on' => '2027-01-01', 'basic' => 10000, 'housing' => 3000, 'transport' => 500, 'other' => 250, 'reason' => 'Yearly review']);
        $record($this->hr, $this->person, ['effective_on' => '2027-07-01', 'basic' => 12000, 'reason' => 'Promotion']);

        $pay = app(Pay::class);
        $current = $pay->current($this->person);
        $this->assertSame(['2027-01-01', 'AED', '10000.00', 13750.0, $this->hr->id], [$current->effective_on->toDateString(), $current->currency, $current->basic, $current->gross(), $current->created_by]);
        $this->assertSame(12500.5, $pay->current($this->person, CarbonImmutable::parse('2026-12-31'))->gross());
        $this->assertSame(12000.0, $pay->current($this->person, CarbonImmutable::parse('2027-07-01'))->gross());
        $this->assertNull($pay->current($this->person, CarbonImmutable::parse('2025-12-31')));
        $this->assertNull($pay->current($this->other));
        $this->assertCount(3, $pay->history($this->person));

        // Amounts are encrypted at rest and never reach the audit log.
        $stored = (array) DB::table('employee_pay')->orderBy('id')->first();
        $this->assertStringNotContainsString('9000', $stored['basic'].$stored['housing']);
        $this->assertSame(3, AuditLog::query()->where('action', 'employee_pay_recorded')->count());
        $this->assertStringNotContainsString('9000', (string) json_encode(AuditLog::query()->where('action', 'employee_pay_recorded')->get(['before', 'after', 'context'])));

        // HR sees the history, and that they looked is recorded.
        $this->assertSame(0, AuditLog::query()->where('action', Pay::VIEWED)->count());
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('Sami Staff')->assertSee('Sales executive')->assertSee('Mona Manager')
            ->assertSee('AED 13,750.00')->assertSee('Pay history')->assertSee('Promotion')->assertSee('Not yet in force')->assertSee('Record a pay change');
        $viewed = AuditLog::query()->where('action', Pay::VIEWED)->sole();
        $this->assertSame([$this->hr->id, 'user', (string) $this->person->id], [$viewed->user_id, $viewed->entity_type, (string) $viewed->entity_id]);

        // The person sees their own current pay, not the history or the form, and that is not an audited view.
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('My file')->assertSee('AED 13,750.00')->assertDontSee('Pay history')->assertDontSee('Promotion')->assertDontSee('Record a pay change')
            ->assertDontSee('Save organisation');
        $this->assertSame(1, AuditLog::query()->where('action', Pay::VIEWED)->count());

        // Their manager sees the organisation part only; other staff see nothing.
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()
            ->assertSee('Sales executive')->assertSee('Westwind Gulf')
            ->assertDontSee('13,750')->assertDontSee('10,000')->assertDontSee('Pay history')->assertDontSee('Bank')->assertDontSee('Dependants');
        $this->actingAsStaff($this->other)->get(route('hr.people.file', $this->person))->assertForbidden();
        $this->assertSame(1, AuditLog::query()->where('action', Pay::VIEWED)->count());

        // Nothing about pay is on the lists.
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertDontSee('13,750');
        $this->assertSame(1, AuditLog::query()->where('action', Pay::VIEWED)->count());
    }

    public function test_bank_and_personal_details_are_kept_by_hr_and_hidden_from_managers(): void
    {
        $bank = fn (User $actor) => $this->actingAsStaff($actor)->put(route('hr.people.file.bank', $this->person), ['bank_name' => 'Emirates NBD', 'bank_account' => 'AE070331234567890123456']);
        $personal = fn (User $actor, array $data = []) => $this->actingAsStaff($actor)->put(route('hr.people.file.personal', $this->person), [
            'gender' => 'male', 'marital_status' => 'married', 'date_of_birth' => '1990-05-04', 'nationality' => 'Indian', 'work_email' => 'sami@example.test', 'previous_employee_no' => 'OLD-77', ...$data,
        ]);

        $bank($this->person)->assertForbidden();
        $bank($this->manager)->assertForbidden();
        $personal($this->person)->assertForbidden();
        $personal($this->hr, ['gender' => 'unknown'])->assertSessionHasErrors('gender');
        $personal($this->hr, ['work_email' => 'not an email'])->assertSessionHasErrors('work_email');

        $bank($this->hr)->assertRedirect(route('hr.people.file', $this->person).'#bank')->assertSessionHas('hr_status');
        $personal($this->hr)->assertSessionHas('hr_status');

        $profile = EmployeeProfile::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['Emirates NBD', 'AE070331234567890123456', 'male', 'married', '1990-05-04', 'sami@example.test', 'OLD-77'], [
            $profile->bank_name, $profile->bank_account, $profile->gender, $profile->marital_status, $profile->date_of_birth->toDateString(), $profile->work_email, $profile->previous_employee_no,
        ]);
        $stored = (array) DB::table('employee_profiles')->where('id', $profile->id)->first();
        $this->assertStringNotContainsString('AE0703', $stored['bank_account']);
        $this->assertStringNotContainsString('Emirates', $stored['bank_name']);
        $this->assertStringNotContainsString('AE0703', (string) json_encode(AuditLog::query()->get(['before', 'after', 'context'])));

        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('AE070331234567890123456')->assertSee('Married')->assertSee('OLD-77');
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('AE070331234567890123456')->assertDontSee('Save bank details');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertDontSee('AE0703')->assertDontSee('Emirates NBD')->assertDontSee('OLD-77');
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertDontSee('AE0703');
    }

    public function test_a_person_keeps_their_own_dependants_and_others_cannot(): void
    {
        $add = fn (User $actor, User $member, array $data = []) => $this->actingAsStaff($actor)->post(route('hr.people.dependants.store', $member), ['name' => 'Asha Staff', 'relation' => 'spouse', 'date_of_birth' => '1991-02-03', 'is_nominee' => 1, ...$data]);

        $add($this->other, $this->person)->assertForbidden();
        $add($this->manager, $this->person)->assertForbidden();
        $add($this->person, $this->person, ['relation' => 'friend'])->assertSessionHasErrors('relation');
        $add($this->person, $this->person, ['date_of_birth' => '2030-01-01'])->assertSessionHasErrors('date_of_birth');
        $add($this->person, $this->person)->assertRedirect(route('hr.people.file', $this->person).'#dependants')->assertSessionHas('hr_status');
        $add($this->hr, $this->person, ['name' => 'Ravi Staff', 'relation' => 'child', 'is_nominee' => 0])->assertSessionHas('hr_status');

        $spouse = EmployeeDependant::query()->where('name', 'Asha Staff')->sole();
        $this->assertSame([$this->person->id, 'spouse', '1991-02-03', true], [$spouse->user_id, $spouse->relation, $spouse->date_of_birth->toDateString(), $spouse->is_nominee]);
        $this->assertCount(2, $this->person->employeeDependants);

        $change = ['name' => 'Asha S. Staff', 'relation' => 'spouse', 'is_nominee' => 0];
        $this->actingAsStaff($this->other)->put(route('hr.dependants.update', $spouse), $change)->assertForbidden();
        $this->actingAsStaff($this->manager)->delete(route('hr.dependants.destroy', $spouse))->assertForbidden();
        $this->actingAsStaff($this->person)->put(route('hr.dependants.update', $spouse), $change)->assertSessionHas('hr_status');
        $this->assertSame(['Asha S. Staff', null, false], [$spouse->refresh()->name, $spouse->date_of_birth, $spouse->is_nominee]);

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Dependants and nominees (2)')->assertSee('Asha S. Staff')->assertSee('Ravi Staff');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertDontSee('Asha S. Staff');

        $this->actingAsStaff($this->person)->delete(route('hr.dependants.destroy', $spouse))->assertSessionHas('hr_status');
        $this->assertSame(['Ravi Staff'], EmployeeDependant::query()->pluck('name')->all());
        $this->assertSame(2, AuditLog::query()->where('action', 'employee_dependant_added')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'employee_dependant_removed')->count());
    }

    public function test_a_consultant_cannot_request_leave_and_their_file_says_what_does_not_apply(): void
    {
        $leave = fn (User $user) => $this->actingAsStaff($user)->post(route('hr.leave.store'), ['type' => 'annual', 'starts_on' => '2027-05-03', 'ends_on' => '2027-05-04']);

        $this->actingAsStaff($this->hr)->put(route('hr.people.file.organisation', $this->person), ['employment_type' => 'consultant'])->assertSessionHas('hr_status');
        $this->assertTrue(EmployeeProfile::query()->where('user_id', $this->person->id)->sole()->isConsultant());

        $leave($this->person)->assertSessionHas('hr_error', 'Leave does not apply to consultants. Agree time away with the person you report to.');
        $this->assertSame(0, LeaveRequest::query()->count());

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('leave, medical cover, visa and gratuity do not apply');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('engaged as a consultant');

        // Employees and labour ask as before.
        $this->actingAsStaff($this->hr)->put(route('hr.people.file.organisation', $this->person), ['employment_type' => 'labour']);
        $leave($this->person->fresh())->assertSessionHas('hr_status');
        $leave($this->other->fresh())->assertSessionHas('hr_status');
        $this->assertSame(2, LeaveRequest::query()->count());
    }

    public function test_the_file_page_opens_for_the_person_their_manager_and_hr_only(): void
    {
        $machine = User::factory()->role(Role::MachineService)->create();

        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('My file')->assertSee('No employee number yet')->assertSee('Add a dependant');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Sami Staff')->assertSee('Notice period');
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $this->person))->assertOk()->assertSee('Save organisation')->assertSee('No pay is recorded yet');
        $this->actingAsStaff($this->other)->get(route('hr.people.file', $this->person))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.people.file', $this->manager))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $machine))->assertNotFound();
    }

    public function test_hr_keeps_the_whole_file_on_the_staff_file_page(): void
    {
        $file = route('hr.people.file', $this->person);
        $this->actingAsStaff($this->hr)->get($file)->assertOk()
            ->assertSee('<select id="per-title" name="title"', false)->assertSee('id="per-name"', false)
            ->assertSee('id="per-phone"', false)->assertSee('Change employment details');
        $this->actingAsStaff($this->manager)->get($file)->assertOk()->assertDontSee('id="per-name"', false)->assertDontSee('Change employment details');

        $this->actingAsStaff($this->hr)->put(route('hr.people.file.personal', $this->person), ['title' => 'Sir'])->assertSessionHasErrors('title');
        $this->actingAsStaff($this->hr)->put(route('hr.people.file.personal', $this->person), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAsStaff($this->hr)->put(route('hr.people.file.personal', $this->person), [
            'title' => 'Mr', 'name' => 'Sami Ahmed Staff', 'personal_phone' => '+971 50 111 2222', 'emergency_contact' => 'Rania, wife, +971 50 333 4444',
        ])->assertRedirect($file.'#personal')->assertSessionHas('hr_status', 'Sami Ahmed Staff\'s personal details are saved.');

        $this->person->refresh();
        $this->assertSame('Sami Ahmed Staff', $this->person->name);
        $this->assertSame(['Mr', '+971 50 111 2222', 'Rania, wife, +971 50 333 4444'], [$this->person->employeeProfile->title, $this->person->employeeProfile->personal_phone, $this->person->employeeProfile->emergency_contact]);
        $audit = AuditLog::query()->where('action', 'employee_personal_saved')->latest('id')->first();
        $this->assertSame('Sami Staff', $audit->before['name']);
        $this->assertStringNotContainsString('111 2222', json_encode($audit->after));

        $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->person), [
            'back' => 'file', 'employee_no' => 'AE-0042', 'joined_on' => '2027-02-01', 'probation_ends_on' => '2027-08-01', 'annual_leave_days' => '30',
        ])->assertRedirect($file.'#employment');
        $this->assertSame(['AE-0042', '2027-02-01', 30.0], [$this->person->employeeProfile->fresh()->employee_no, $this->person->employeeProfile->fresh()->joined_on->toDateString(), (float) $this->person->employeeProfile->fresh()->annual_leave_days]);
        $this->actingAsStaff($this->hr)->get($file)->assertOk()->assertSee('AE-0042')->assertSee('1 Feb 2027')->assertSee('Rania, wife');

        $this->actingAsStaff($this->manager)->put(route('hr.people.file.personal', $this->person), ['name' => 'Someone Else'])->assertForbidden();
        $this->assertSame('Sami Ahmed Staff', $this->person->fresh()->name);
    }

    public function test_hr_changes_the_department_manager_buddy_and_documents_on_the_staff_file(): void
    {
        $file = route('hr.people.file', $this->person);
        $department = Department::factory()->create(['name' => 'Customer care']);
        $organisation = fn (array $data) => $this->actingAsStaff($this->hr)->put(route('hr.people.file.organisation', $this->person), ['employment_type' => 'employee', ...$data]);

        $this->actingAsStaff($this->hr)->get($file)->assertOk()->assertSee('id="org-department"', false)->assertSee('id="org-manager"', false)
            ->assertSee('Add or renew a document')->assertSee('Onboarding buddy');

        $organisation(['reports_to_id' => $this->person->id])->assertSessionHasErrors('reports_to_id');
        $this->manager->forceFill(['reports_to_id' => $this->person->id])->save();
        $organisation(['reports_to_id' => $this->manager->id])->assertSessionHas('hr_error');
        $this->manager->forceFill(['reports_to_id' => null])->save();

        $organisation(['department_id' => $department->id, 'reports_to_id' => $this->other->id])->assertRedirect($file.'#organisation')->assertSessionHas('hr_status');
        $this->person->refresh();
        $this->assertSame([$department->id, $this->other->id], [$this->person->department_id, $this->person->reports_to_id]);
        $this->assertEquals(['reports_to_id' => $this->manager->id, 'department_id' => null], AuditLog::query()->where('action', 'employee_line_saved')->sole()->before);

        // A form that leaves the line out keeps it.
        $organisation(['designation' => 'Pricing lead'])->assertSessionHas('hr_status');
        $this->assertSame($this->other->id, $this->person->fresh()->reports_to_id);

        $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->person), ['back' => 'file', 'buddy_id' => $this->manager->id])->assertRedirect($file.'#employment');
        $this->actingAsStaff($this->hr)->get($file)->assertOk()->assertSee('Customer care')->assertSee('Mona Manager');

        $this->actingAsStaff($this->hr)->post(route('hr.documents.store', $this->person), ['back' => 'file', 'kind' => 'passport', 'number' => 'P1234567', 'expires_on' => '2030-01-01'])
            ->assertRedirect($file.'#documents');
        $document = $this->person->employeeDocuments()->sole();
        $this->actingAsStaff($this->hr)->get($file)->assertOk()->assertSee('P1234567')->assertSee('1 Jan 2030');
        $this->actingAsStaff($this->hr)->delete(route('hr.documents.destroy', $document), ['back' => 'file'])->assertRedirect($file.'#documents');
        $this->assertSame(0, $this->person->employeeDocuments()->count());

        $this->actingAsStaff($this->manager)->put(route('hr.people.file.organisation', $this->person), ['employment_type' => 'employee', 'reports_to_id' => $this->manager->id])->assertForbidden();
    }

    public function test_nationality_is_chosen_from_a_list_and_an_older_typed_value_is_kept(): void
    {
        $person = User::factory()->role(Role::Employee)->create();
        EmployeeProfile::factory()->create(['user_id' => $person->id, 'nationality' => 'Dual Indian/British']);
        $hr = User::factory()->role(Role::HumanResources)->create();
        $save = fn (string $nationality) => $this->actingAsStaff($hr)->put(route('hr.people.file.personal', $person), ['nationality' => $nationality]);

        $this->actingAsStaff($hr)->get(route('hr.people.file', $person))->assertOk()
            ->assertSee('<select id="per-nat" name="nationality"', false)
            ->assertSee('<option value="Dual Indian/British" selected>', false)
            ->assertSee('<option value="Filipino"', false);
        $this->actingAsStaff($person)->get(route('hr.people.file', $person))->assertOk()->assertSee('<select id="cr-nationality" name="nationality"', false);

        $save('Dual Indian/British')->assertSessionHasNoErrors();
        $save('Nowhere')->assertSessionHasErrors('nationality');
        $save('Filipino')->assertSessionHasNoErrors();
        $this->assertSame('Filipino', $person->employeeProfile()->value('nationality'));
    }
}
