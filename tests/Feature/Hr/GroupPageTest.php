<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrLink;
use App\Models\HrLinkFigure;
use App\Models\HrLinkOrgUnit;
use App\Models\HrLinkPay;
use App\Models\HrLinkPerson;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The head office's Group page: only for HR for the whole group and administrators, only once a subsidiary is linked,
 * pay only for people who see pay for the whole group and only where it was agreed, and a directory that labels each
 * person with their install and downloads without a file extension.
 */
class GroupPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private HrLink $link;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Group Admin']);
        $company = HrCompany::factory()->create(['name' => 'SAMPLE Home Company']);
        $local = User::factory()->role(Role::Employee)->create(['name' => 'SAMPLE Local Person']);
        EmployeeProfile::factory()->create(['user_id' => $local->id, 'company_id' => $company->id, 'joined_on' => '2024-01-01']);

        $this->link = HrLink::factory()->sharing()->create(['remote_name' => 'SAMPLE Gulf Subsidiary']);
        HrLinkOrgUnit::query()->create(['link_id' => $this->link->id, 'kind' => 'company', 'external_id' => '1', 'name' => 'SAMPLE Gulf Trading', 'is_branch' => false, 'is_active' => true]);
        HrLinkPerson::query()->create(['link_id' => $this->link->id, 'external_id' => '11', 'name' => 'SAMPLE Remote Person', 'work_email' => 'remote@example.com', 'job_title' => 'Planner', 'company_external_id' => '1', 'status' => 'active']);
        HrLinkPerson::query()->create(['link_id' => $this->link->id, 'external_id' => '12', 'name' => '=HYPERLINK("http://evil.example")', 'company_external_id' => '1', 'status' => 'active']);
        HrLinkFigure::query()->create(['link_id' => $this->link->id, 'company_external_id' => '1', 'month' => now()->format('Y-m'), 'headcount' => 40, 'joiners' => 3, 'leavers' => 1]);
        HrLinkPay::query()->create(['link_id' => $this->link->id, 'kind' => HrLinkPay::RUN, 'external_id' => 'r1', 'data' => ['id' => 'r1', 'company_id' => '1', 'year' => 2026, 'month' => 11, 'currency' => 'USD', 'people' => 40, 'gross' => 123456.5, 'deductions' => 1000, 'net' => 122456.5]]);
    }

    public function test_group_hr_sees_the_whole_group_with_each_person_labelled(): void
    {
        $page = $this->actingAsStaff($this->admin)->get(route('hr.group.index'));

        $page->assertOk()
            ->assertSee('SAMPLE Gulf Subsidiary')
            ->assertSee('SAMPLE Remote Person')
            ->assertSee('SAMPLE Local Person')
            ->assertSee('Headcount by install')
            ->assertDontSee('122,456.50');

        $this->actingAsStaff($this->admin)->get(route('hr.group.index', ['q' => 'planner']))
            ->assertOk()->assertSee('SAMPLE Remote Person')->assertDontSee('SAMPLE Local Person');
        $this->actingAsStaff($this->admin)->get(route('hr.group.index', ['install' => 'here']))
            ->assertOk()->assertSee('SAMPLE Local Person')->assertDontSee('SAMPLE Remote Person');
        $this->actingAsStaff($this->admin)->get(route('hr.group.index', ['company' => $this->link->id.':1']))
            ->assertOk()->assertSee('SAMPLE Remote Person')->assertDontSee('SAMPLE Local Person');
    }

    public function test_pay_shows_only_where_agreed_and_only_to_people_who_see_all_pay(): void
    {
        $this->link->forceFill(['share_pay' => true, 'accept_pay' => true])->save();
        $groupHrWithoutPay = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($groupHrWithoutPay)->create();

        $this->actingAsStaff($this->admin)->get(route('hr.group.index'))->assertOk()->assertSee('Pay by install')->assertSee('122,456.50');
        $this->actingAsStaff($groupHrWithoutPay)->get(route('hr.group.index'))->assertOk()->assertDontSee('Pay by install')->assertDontSee('122,456.50');
    }

    public function test_company_hr_employees_and_installs_without_subsidiaries_are_kept_out(): void
    {
        $companyHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($companyHr)->company(HrCompany::query()->firstOrFail())->create();
        $employee = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($companyHr)->get(route('hr.group.index'))->assertForbidden();
        $this->actingAsStaff($employee)->get(route('hr.group.index'))->assertForbidden();
        $this->actingAsStaff($companyHr)->get(route('hr.group.download', ['format' => 'csv']))->assertForbidden();

        $this->actingAsStaff($this->admin)->get(route('hr.index'))->assertSee(route('hr.group.index'), false);

        $this->link->forceFill(['status' => HrLink::ENDED, 'data_kept' => false])->save();
        $this->actingAsStaff($this->admin)->get(route('hr.group.index'))->assertNotFound();
    }

    public function test_an_ended_link_whose_data_was_kept_is_shown_as_no_longer_linked(): void
    {
        $this->link->forceFill(['status' => HrLink::ENDED, 'ended_at' => now()])->save();

        $this->actingAsStaff($this->admin)->get(route('hr.group.index'))->assertOk()->assertSee('No longer linked')->assertSee('SAMPLE Remote Person');
    }

    public function test_the_directory_downloads_without_an_extension_and_guards_formulas(): void
    {
        $url = route('hr.group.download', ['format' => 'csv']);
        $this->assertDoesNotMatchRegularExpression('/\.(csv|xlsx)$/', parse_url($url, PHP_URL_PATH));

        $response = $this->actingAsStaff($this->admin)->get($url);
        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('SAMPLE Gulf Subsidiary', $csv);
        $this->assertStringContainsString('SAMPLE Remote Person', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringNotContainsString('"=HYPERLINK', $csv);
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));

        $this->actingAsStaff($this->admin)->get(route('hr.group.download', ['format' => 'xlsx']))->assertOk();
    }
}
