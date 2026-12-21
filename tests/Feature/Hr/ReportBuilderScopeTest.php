<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveStatus;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Catalogue;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Hr\Reports\Builder\ReportRunner;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrApplication;
use App\Models\HrCompany;
use App\Models\HrCourseEnrolment;
use App\Models\HrExpenseClaim;
use App\Models\HrRequisition;
use App\Models\HrSavedReport;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Reports people build never reach past the scope of whoever runs them: on a group of SAMPLE Gulf (UAE, with an Abu
 * Dhabi branch) and SAMPLE Oman, the Gulf company's HR gets no Oman row through any dataset, filter, condition or
 * grouping; pay columns are offered only to people who see pay and filled only for the people whose pay they see; a
 * manager reads only their team; a shared report runs with the scope of whoever opens it.
 */
class ReportBuilderScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $branch;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $gulfPayHr;

    private User $omanViewer;

    private User $manager;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'currency' => 'AED']);
        $this->branch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM', 'currency' => 'OMR']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = $this->staffIn($this->gulf, 'Hadi Gulf HR', Role::HumanResources);
        HrAccessGrant::factory()->holder($this->gulfHr)->company($this->gulf)->create();
        $this->gulfPayHr = $this->staffIn($this->gulf, 'Pia Gulf Pay', Role::HumanResources);
        HrAccessGrant::factory()->holder($this->gulfPayHr)->company($this->gulf)->seesPay()->create();
        $this->omanViewer = $this->staffIn($this->oman, 'Vera Oman Viewer');
        HrAccessGrant::factory()->holder($this->omanViewer)->country('OM')->viewer()->create();
        $this->manager = $this->staffIn($this->oman, 'Mo Manager');

        $this->inGulf = $this->staffIn($this->gulf, 'Gus Gulfperson', reportsTo: $this->manager);
        $this->inBranch = $this->staffIn($this->branch, 'Bea Branchperson');
        $this->inOman = $this->staffIn($this->oman, 'Ola Omanperson', reportsTo: $this->manager);

        foreach ([$this->inGulf, $this->inBranch, $this->inOman] as $person) {
            $short = explode(' ', $person->name)[1];
            LeaveRequest::factory()->create(['user_id' => $person->id, 'starts_on' => '2027-04-05', 'ends_on' => '2027-04-06', 'days' => 2, 'status' => LeaveStatus::Approved]);
            EmployeeDocument::factory()->create(['user_id' => $person->id, 'expires_on' => '2027-05-01']);
            EmployeeMovement::factory()->create(['user_id' => $person->id, 'effective_on' => '2027-04-01', 'reason' => 'SAMPLE move of '.$short]);
            HrTravelRequest::factory()->create(['user_id' => $person->id, 'purpose' => 'SAMPLE trip of '.$short]);
            HrExpenseClaim::factory()->create(['user_id' => $person->id, 'title' => 'SAMPLE claim of '.$short, 'total' => '100.00', 'payable' => '100.00']);
            HrCourseEnrolment::factory()->create(['user_id' => $person->id, 'assigned_on' => '2027-04-01']);
            EmployeePay::factory()->create(['user_id' => $person->id, 'effective_on' => '2027-01-01', 'currency' => 'USD', 'basic' => '5000.00', 'housing' => '1000.00']);
        }

        $gulfRequisition = HrRequisition::factory()->approved()->create(['title' => 'SAMPLE Gulf driver', 'company_id' => $this->gulf->id, 'requested_by' => $this->gulfHr->id]);
        $omanRequisition = HrRequisition::factory()->approved()->create(['title' => 'SAMPLE Oman driver', 'company_id' => $this->oman->id, 'requested_by' => $this->groupHr->id]);
        HrApplication::factory()->create(['requisition_id' => $gulfRequisition->id]);
        HrApplication::factory()->create(['requisition_id' => $omanRequisition->id]);
    }

    private function staffIn(HrCompany $company, string $name, Role $role = Role::Employee, ?User $reportsTo = null): User
    {
        $user = User::factory()->role($role)->create(['name' => $name, 'reports_to_id' => $reportsTo?->id]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2025-01-01']);

        return $user->load('employeeProfile');
    }

    /**
     * Runs a report for someone and gives back its rows.
     *
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private function rows(User $actor, array $input, bool $strict = true): array
    {
        $audience = Audience::for($actor);
        $definition = ReportDefinition::parse($input, app(Catalogue::class), $audience, $strict);

        return (array) app(ReportRunner::class)->run($definition, $audience, 1000)->rows;
    }

    /** @return array<string, list<string>> The columns that name who or which company each row is about. */
    private function identifying(): array
    {
        return [
            'people' => ['name', 'company'],
            'leave_requests' => ['name', 'company'],
            'leave_balances' => ['name', 'company'],
            'attendance_days' => ['name', 'company'],
            'movements' => ['name', 'company'],
            'joiners_leavers' => ['name', 'company'],
            'documents' => ['name', 'company'],
            'travel' => ['name', 'company'],
            'expense_claims' => ['name', 'company'],
            'requisitions' => ['title', 'company'],
            'candidates' => ['position', 'company'],
            'learning' => ['name', 'company'],
        ];
    }

    public function test_company_hr_gets_no_row_of_another_company_through_any_dataset_filter_condition_or_grouping(): void
    {
        foreach ($this->identifying() as $dataset => $columns) {
            $base = ['dataset' => $dataset, 'columns' => $columns] + ($dataset === 'attendance_days' ? ['date_from' => '2027-04-01', 'date_to' => '2027-04-14'] : []);
            $rows = $this->rows($this->gulfHr, $base);
            $this->assertNotSame([], $rows, $dataset.' lists the Gulf rows');

            foreach ($rows as $row) {
                $this->assertContains($row['company'], ['SAMPLE Gulf', 'SAMPLE Gulf Abu Dhabi'], $dataset.' stays inside the Gulf');
            }

            $this->assertSame([], $this->rows($this->gulfHr, $base + ['company_id' => $this->oman->id]), $dataset.': the Oman company filter finds nothing');
            $this->assertSame([], $this->rows($this->gulfHr, $base + ['country' => 'OM']), $dataset.': the Oman country filter finds nothing');
            $this->assertSame([], $this->rows($this->gulfHr, $base + ['conditions' => [['column' => 'company', 'op' => 'contains', 'value' => 'Oman']]]), $dataset.': a condition on Oman finds nothing');

            $grouped = $this->rows($this->gulfHr, $base + ['group_by' => 'company']);
            $this->assertNotContains('SAMPLE Oman', array_column($grouped, '_group'), $dataset.': grouping shows no Oman group');

            $groupHr = $this->rows($this->groupHr, $base + ['group_by' => 'company']);
            $this->assertContains('SAMPLE Oman', array_column($groupHr, '_group'), $dataset.': group HR does see Oman');
        }

        // The page itself: an Oman name never appears for the Gulf's HR.
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.preview', ['dataset' => 'people', 'columns' => ['name', 'company']]))
            ->assertOk()->assertSee('Gus Gulfperson')->assertSee('Bea Branchperson')->assertDontSee('Ola Omanperson');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.preview.download', ['format' => 'csv', 'dataset' => 'people', 'columns' => ['name'], 'country' => 'OM']))
            ->assertOk()->assertDontSee('Ola Omanperson');
    }

    public function test_a_viewer_reads_their_country_and_cannot_use_hiring_data(): void
    {
        $names = array_column($this->rows($this->omanViewer, ['dataset' => 'people', 'columns' => ['name']]), 'name');
        $this->assertContains('Ola Omanperson', $names);
        $this->assertNotContains('Gus Gulfperson', $names);

        $this->expectException(ValidationException::class);
        $this->rows($this->omanViewer, ['dataset' => 'requisitions', 'columns' => ['title']]);
    }

    public function test_a_manager_reads_only_their_own_team_and_no_hr_only_column_or_dataset(): void
    {
        $names = array_column($this->rows($this->manager, ['dataset' => 'leave_requests', 'columns' => ['name']]), 'name');
        sort($names);
        $this->assertSame(['Gus Gulfperson', 'Ola Omanperson'], $names);

        $this->actingAsStaff($this->manager)->get(route('hr.reports.custom.index'))->assertOk()
            ->assertSee('Leave requests')->assertDontSee('Hiring requisitions')->assertDontSee('Movements');
        $this->actingAsStaff($this->manager)->get(route('hr.reports.custom.preview', ['dataset' => 'people', 'columns' => ['name', 'email']]))
            ->assertSessionHasErrors('columns');
        $this->actingAsStaff($this->manager)->get(route('hr.reports.custom.preview', ['dataset' => 'movements', 'columns' => ['name']]))
            ->assertSessionHasErrors('dataset');

        $nobody = User::factory()->role(Role::Employee)->create();
        $this->actingAsStaff($nobody)->get(route('hr.reports.custom.index'))->assertForbidden();
        $this->actingAsStaff($nobody)->get(route('hr.reports.dashboard'))->assertForbidden();
    }

    public function test_pay_columns_are_offered_only_with_pay_access_and_filled_only_for_people_whose_pay_is_open(): void
    {
        $input = ['dataset' => 'people', 'columns' => ['name', 'gross_pay', 'pay_currency']];

        try {
            $this->rows($this->gulfHr, $input);
            $this->fail('A pay column was accepted from HR without pay access.');
        } catch (ValidationException $refused) {
            $this->assertArrayHasKey('columns', $refused->errors());
        }

        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.create', ['dataset' => 'people']))->assertOk()->assertDontSee('Gross pay');
        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.reports.custom.create', ['dataset' => 'people']))->assertOk()->assertSee('Gross pay');

        $paid = collect($this->rows($this->gulfPayHr, $input))->keyBy('name');
        $this->assertSame(6000.0, $paid['Gus Gulfperson']['gross_pay']);
        $this->assertSame('USD', $paid['Bea Branchperson']['pay_currency']);
        $this->assertFalse($paid->has('Ola Omanperson'));

        // A report saved by someone who sees pay, shared and opened by HR who does not: the pay columns are left out.
        $report = HrSavedReport::factory()->ownedBy($this->gulfPayHr)->shared()->defined($input)->create(['name' => 'Gulf pay']);
        $rows = $this->rows($this->gulfHr, $report->definition, strict: false);
        $this->assertSame(['name'], array_keys($rows[0]));
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.show', $report))->assertOk()
            ->assertSee('Left out because you cannot see them: Gross pay, Pay currency.')->assertDontSee('6,000.00');

        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.reports.custom.show', $report))->assertOk()->assertSee('6,000.00');
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_sensitive_exported')->where('entity_type', 'hr_report')->count());
    }

    public function test_a_shared_report_runs_with_the_scope_of_whoever_opens_it_and_a_private_one_opens_for_its_owner_only(): void
    {
        $shared = HrSavedReport::factory()->ownedBy($this->groupHr)->shared()->defined(['dataset' => 'people', 'columns' => ['name']])->create(['name' => 'Everyone']);
        $private = HrSavedReport::factory()->ownedBy($this->groupHr)->defined(['dataset' => 'people', 'columns' => ['name']])->create(['name' => 'Mine']);

        $this->actingAsStaff($this->groupHr)->get(route('hr.reports.custom.show', $shared))->assertOk()->assertSee('Ola Omanperson');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.show', $shared))->assertOk()
            ->assertSee('Gus Gulfperson')->assertDontSee('Ola Omanperson');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.download', ['hrSavedReport' => $shared, 'format' => 'csv']))->assertOk()->assertDontSee('Ola Omanperson');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.index'))->assertSee('Everyone')->assertDontSee('Mine');

        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.show', $private))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.download', ['hrSavedReport' => $private, 'format' => 'xlsx']))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.reports.custom.duplicate', $private))->assertForbidden();

        // Someone else's shared report: open and copy, never change.
        $this->actingAsStaff($this->gulfHr)->put(route('hr.reports.custom.update', $shared), ['name' => 'Mine now', 'dataset' => 'people', 'columns' => ['name']])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->delete(route('hr.reports.custom.destroy', $shared))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.reports.custom.pin', $shared), ['pinned' => 1])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.reports.custom.schedule', $shared), ['frequency' => 'weekly', 'weekday' => 1])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.reports.custom.duplicate', $shared))->assertRedirect();
        $this->assertSame(1, HrSavedReport::query()->where('owner_id', $this->gulfHr->id)->count());

        // A report shared by Oman's viewer is not listed for the Gulf's HR: their parts of the group do not meet.
        $omanShared = HrSavedReport::factory()->ownedBy($this->omanViewer)->shared()->create(['name' => 'Oman list']);
        $this->actingAsStaff($this->gulfHr)->get(route('hr.reports.custom.show', $omanShared))->assertForbidden();
        $this->actingAsStaff($this->groupHr)->get(route('hr.reports.custom.show', $omanShared))->assertOk();
    }

    public function test_nothing_outside_the_catalogue_reaches_a_query(): void
    {
        $refused = function (array $input, string $field): void {
            try {
                $this->rows($this->groupHr, $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        };

        $refused(['dataset' => 'users', 'columns' => ['name']], 'dataset');
        $refused(['dataset' => 'people', 'columns' => ['name', 'users.password']], 'columns');
        $refused(['dataset' => 'people', 'columns' => ['name'], 'sort' => 'name; drop table users'], 'sort');
        $refused(['dataset' => 'people', 'columns' => ['name'], 'group_by' => '1) or (1=1'], 'group_by');
        $refused(['dataset' => 'people', 'columns' => ['name'], 'conditions' => [['column' => 'u.password', 'op' => 'eq', 'value' => 'x']]], 'conditions.0.column');
        $refused(['dataset' => 'people', 'columns' => ['name'], 'conditions' => [['column' => 'name', 'op' => 'like', 'value' => 'x']]], 'conditions.0.op');
        $refused(['dataset' => 'people', 'columns' => ['name'], 'conditions' => [['column' => 'joined_on', 'op' => 'gt', 'value' => "2020-01-01' or '1'='1"]]], 'conditions.0.value');
        $refused(['dataset' => 'people', 'columns' => ['name'], 'group_by' => 'company', 'aggregate' => 'sum', 'aggregate_column' => 'gross_pay'], 'aggregate_column');

        // A value is bound, never written into SQL: a quote in it finds nothing rather than breaking the query.
        $this->assertSame([], $this->rows($this->groupHr, ['dataset' => 'people', 'columns' => ['name'], 'conditions' => [['column' => 'name', 'op' => 'eq', 'value' => "x' or '1'='1"]]]));
    }
}
