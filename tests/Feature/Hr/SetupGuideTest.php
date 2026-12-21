<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrSections;
use App\Hr\Reports\BulkUpload;
use App\Hr\Setup\SetupGuide;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** The setup guide: which step is next, what counts as done, who may do what, and the way back from the HR pages. */
class SetupGuideTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    private User $hr;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->role(Role::Administrator)->create();
        $this->hr = User::factory()->role(Role::HumanResources)->create(['reports_to_id' => $this->admin->id]);
        $this->staff = User::factory()->role(Role::Employee)->create(['reports_to_id' => $this->admin->id]);
    }

    public function test_the_guide_is_for_hr_and_administrators_only(): void
    {
        foreach ([$this->admin, $this->hr] as $user) {
            $this->actingAsStaff($user)->get(route('hr.setup.index'))->assertOk()->assertSee('Set up HR Centre');
        }

        $this->actingAsStaff($this->staff)->get(route('hr.setup.index'))->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.setup.staff-list'))->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.setup.go', 'grades'))->assertForbidden();
        $this->actingAsStaff($this->staff)->put(route('hr.setup.mark', 'grades'), ['state' => 'done'])->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.index'))->assertOk()->assertDontSee('data-setup-card', false);
    }

    public function test_group_hr_turns_sections_off_and_on_again(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.setup.index'))->assertOk()->assertSee('Sections in use')->assertSee('id="section-comp_off"', false);
        $this->actingAsStaff($this->staff)->put(route('hr.setup.sections'), ['on' => []])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.setup.sections'), ['on' => ['nonsense']])->assertSessionHasErrors('on.0');

        $everythingBut = array_values(array_diff(array_keys(HrSections::SECTIONS), ['comp_off', 'travel']));
        $this->actingAsStaff($this->hr)->put(route('hr.setup.sections'), ['on' => $everythingBut])->assertRedirect(route('hr.setup.index').'#sections');

        $this->actingAsStaff($this->staff)->get(route('hr.travel.index'))->assertRedirect(route('hr.index'))
            ->assertSessionHas('hr_error', 'Travel & expenses is turned off for this company. HR can turn it on again in the setup guide.');
        $this->actingAsStaff($this->staff)->post(route('hr.comp-off.store'), ['worked_on' => '2027-01-02', 'reason' => 'Shipment'])->assertRedirect(route('hr.index'));
        $page = $this->actingAsStaff($this->staff)->get(route('hr.index'))->assertOk();
        $page->assertDontSee('href="'.route('hr.travel.index').'"', false)->assertDontSee('value="comp_off"', false)->assertSee('href="'.route('hr.attendance.index').'"', false);
        $this->actingAsStaff($this->staff)->post(route('hr.leave.store'), ['type' => 'comp_off', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01'])->assertSessionHas('hr_error');

        $this->actingAsStaff($this->hr)->put(route('hr.setup.sections'), ['on' => array_keys(HrSections::SECTIONS)]);
        $this->actingAsStaff($this->staff)->get(route('hr.travel.index'))->assertOk();
        $this->actingAsStaff($this->staff)->get(route('hr.index'))->assertSee('value="comp_off"', false);
    }

    public function test_every_step_opens_and_leads_to_a_place_that_is_on_its_page(): void
    {
        $guide = app(SetupGuide::class);

        foreach ($guide->steps() as $key => $step) {
            $this->assertArrayHasKey($step['stage'], SetupGuide::STAGES);
            $this->actingAsStaff($this->admin)->get(route('hr.setup.index', ['step' => $key]))->assertOk()->assertSee($step['title']);
            $this->actingAsStaff($this->admin)->get(route('hr.setup.go', $key))->assertRedirect($step['url']);

            [$url, $anchor] = explode('#', $step['url']) + [1 => null];
            $page = $this->actingAsStaff($this->admin)->get($url)->assertOk();

            // Team, Roles and Settings are tabs of the main app, opened by their own script.
            if ($anchor !== null && parse_url($url, PHP_URL_PATH) !== parse_url(route('portal.home'), PHP_URL_PATH)) {
                $page->assertSee('id="'.$anchor.'"', false);
            }

            foreach ($step['files'] as $file) {
                $this->actingAsStaff($this->admin)->get($file['url'])->assertOk()->assertDownload();
            }
        }
    }

    public function test_a_step_is_done_once_the_records_show_it(): void
    {
        $state = fn (string $key): string => app(SetupGuide::class)->steps()[$key]['state'];

        $this->assertSame('open', $state('companies'));
        $company = HrCompany::factory()->create(['status' => HrCompany::DRAFT, 'country' => 'AE']);
        $this->assertSame('open', $state('companies'), 'A draft company is not finished.');
        $company->update(['status' => HrCompany::CONFIRMED]);
        $this->assertSame('done', $state('companies'));

        HrGrade::factory()->create();
        $this->assertSame('done', $state('grades'));
        $this->assertSame('done', $state('managers'), 'One person at the top reports to nobody.');

        foreach ([$this->hr, $this->staff] as $person) {
            EmployeeProfile::factory()->create(['user_id' => $person->id, 'company_id' => $company->id, 'joined_on' => '2026-01-05']);
        }
        $files = app(SetupGuide::class)->steps()['files'];
        $this->assertSame(['open', 2, 3], [$files['state'], $files['count'], $files['of']]);

        EmployeeDocument::factory()->count(2)->create(['user_id' => $this->staff->id]);
        $this->assertSame(1, app(SetupGuide::class)->steps()['documents']['count'], 'A person counts once.');
    }

    public function test_marking_done_moves_to_the_next_step_and_can_be_taken_back(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.setup.index'))->assertSee('Add your companies and branches');
        $this->actingAsStaff($this->hr)->put(route('hr.setup.mark', 'companies'), ['state' => 'skipped'])->assertRedirect(route('hr.setup.index'));

        $page = $this->actingAsStaff($this->hr)->get(route('hr.setup.index'));
        $this->assertSame('grades', $page->viewData('step')['key']);
        $page->assertSee('skipped for now');

        $this->actingAsStaff($this->hr)->put(route('hr.setup.mark', 'holidays'), ['state' => 'done']);
        $this->actingAsStaff($this->hr)->get(route('hr.setup.index', ['step' => 'holidays']))->assertSee('marked by '.$this->hr->name)->assertSee('Mark as not done');

        $this->actingAsStaff($this->hr)->put(route('hr.setup.mark', 'holidays'), ['state' => 'open']);
        $this->assertSame('open', app(SetupGuide::class)->steps()['holidays']['state']);

        $this->actingAsStaff($this->hr)->put(route('hr.setup.mark', 'holidays'), ['state' => 'maybe'])->assertSessionHasErrors('state');
        $this->actingAsStaff($this->hr)->put(route('hr.setup.mark', 'nothing'), ['state' => 'done'])->assertNotFound();
    }

    public function test_hr_is_shown_but_cannot_mark_an_administrators_step(): void
    {
        $this->actingAsStaff($this->admin)->get(route('hr.setup.index'))->assertSee('Give HR access');
        $this->actingAsStaff($this->admin)->get(route('hr.setup.index', ['step' => 'bot']))->assertSee(route('hr.setup.go', 'bot'), false);

        $this->actingAsStaff($this->hr)->get(route('hr.setup.index', ['step' => 'bot']))->assertOk()
            ->assertSee('An administrator does this step')
            ->assertDontSee('Mark as done');
        $this->actingAsStaff($this->hr)->put(route('hr.setup.mark', 'bot'), ['state' => 'done'])->assertSessionHas('hr_error');
        $this->assertSame('open', app(SetupGuide::class)->steps()['bot']['state']);
    }

    public function test_the_hr_pages_lead_back_to_the_step_until_the_guide_is_opened_again(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.organisation.index'))->assertDontSee('data-setup-bar', false);
        $this->get(route('hr.setup.go', 'grades'));
        $this->get(route('hr.organisation.index'))->assertSee('data-setup-bar', false)->assertSee(route('hr.setup.index', ['step' => 'grades']), false);
        $this->get(route('hr.setup.index'))->assertDontSee('data-setup-bar', false);
        $this->get(route('hr.organisation.index'))->assertDontSee('data-setup-bar', false);
    }

    public function test_the_staff_list_can_be_uploaded_again_as_it_is(): void
    {
        $company = HrCompany::factory()->create(['name' => 'Westwind Test', 'country' => 'AE']);
        $grade = HrGrade::factory()->create(['code' => 'C']);
        EmployeeProfile::factory()->create(['user_id' => $this->staff->id, 'company_id' => $company->id, 'grade_id' => $grade->id, 'joined_on' => '2026-01-05', 'designation' => 'Sales executive']);
        EmployeeProfile::factory()->create(['user_id' => $this->admin->id, 'company_id' => $company->id]);

        $csv = $this->actingAsStaff($this->hr)->get(route('hr.setup.staff-list'))->assertOk()->streamedContent();

        $this->assertStringContainsString($this->staff->email, $csv);
        $this->assertStringNotContainsString($this->hr->email, $csv, 'Nobody uploads their own file.');
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_staff_list_exported')->count());

        $upload = app(BulkUpload::class);
        $checked = $upload->check('changes', $upload->read('changes', $csv), $this->hr);
        $this->assertSame([], $checked['errors']);
        $this->assertSame([], $checked['changes'], 'Nothing changes until something is filled in.');
        $this->actingAsStaff($this->hr)->get(route('hr.reports.upload', ['kind' => 'changes']))->assertSee('<option value="changes" selected>', false);
    }
}
