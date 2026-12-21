<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrPages;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The people directory and the person picker: read in the database a page at a time, for the people HR looks after or
 * a country manager reads, and never more.
 */
class PeopleDirectoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    private User $unplaced;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->inGulf = $this->staffIn($this->gulf, 'Gita Gulf', ['employee_no' => 'AE-0001', 'designation' => 'Sales lead', 'joined_on' => '2025-03-01']);
        $this->inBranch = $this->staffIn($this->gulfBranch, 'Bilal Branch', ['employee_no' => 'AE-0002', 'joined_on' => '2026-11-01', 'probation_ends_on' => '2027-05-01']);
        $this->inOman = $this->staffIn($this->oman, 'Omar Oman', ['employee_no' => 'OM-0001']);
        $this->unplaced = User::factory()->role(Role::Employee)->create(['name' => 'Una Unplaced']);
    }

    /** @param  array<string, mixed>  $file */
    private function staffIn(HrCompany $company, string $name, array $file = []): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, ...$file]);

        return $user;
    }

    private function hr(?callable $grant = null): User
    {
        $hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);

        if ($grant !== null) {
            $grant(HrAccessGrant::factory()->holder($hr))->create();
        }

        return $hr;
    }

    private function viewer(): User
    {
        $manager = User::factory()->role(Role::Manager)->create(['name' => 'Cora Country']);
        HrAccessGrant::factory()->holder($manager)->country('AE')->viewer()->create();

        return $manager;
    }

    public function test_group_hr_sees_everyone_and_each_row_opens_the_full_file(): void
    {
        $hr = $this->hr();

        $this->actingAsStaff($hr)->get(route('hr.people.index'))->assertOk()
            ->assertSee('Everyone in the group.')
            ->assertSee('Gita Gulf')->assertSee('Bilal Branch')->assertSee('Omar Oman')->assertSee('Una Unplaced')
            ->assertSee('Sales lead')->assertSee('AE-0001')
            ->assertSee(route('hr.people.file', $this->inGulf), false)
            ->assertSee(route('hr.index', ['person' => $this->inGulf->id]), false)
            ->assertSee('On probation');
    }

    public function test_country_hr_sees_only_their_country_and_a_company_filter_takes_its_branches(): void
    {
        $hr = $this->hr(fn ($grant) => $grant->country('AE'));

        $this->actingAsStaff($hr)->get(route('hr.people.index'))->assertOk()
            ->assertSee('Gita Gulf')->assertSee('Bilal Branch')
            ->assertDontSee('Omar Oman')->assertDontSee('Una Unplaced')
            ->assertDontSee('<option value="'.$this->oman->id.'"', false);

        $this->actingAsStaff($hr)->get(route('hr.people.index', ['company_id' => $this->gulf->id]))->assertOk()
            ->assertSee('Gita Gulf')->assertSee('Bilal Branch');
        $this->actingAsStaff($hr)->get(route('hr.people.index', ['company_id' => $this->gulfBranch->id]))->assertOk()
            ->assertDontSee('Gita Gulf')->assertSee('Bilal Branch');

        // A company outside the scope is not a filter they can use: the list stays their own people.
        $this->actingAsStaff($hr)->get(route('hr.people.index', ['company_id' => $this->oman->id]))->assertOk()
            ->assertDontSee('Omar Oman')->assertSee('Gita Gulf');
        $this->actingAsStaff($hr)->get(route('hr.people.index', ['country' => 'OM']))->assertOk()->assertDontSee('Omar Oman');
    }

    public function test_the_filters_and_sorting_are_done_in_the_database(): void
    {
        $hr = $this->hr();
        $sales = Department::factory()->create(['name' => 'SAMPLE Sales']);
        $this->inGulf->forceFill(['department_id' => $sales->id, 'reports_to_id' => $this->inOman->id])->save();
        $gone = User::factory()->role(Role::Employee)->create(['name' => 'Lena Left', 'is_active' => false]);
        EmployeeProfile::query()->where('user_id', $this->inOman->id)->update(['resigned_on' => '2027-01-15', 'exit_type' => 'resignation']);

        $names = fn (array $query): array => collect($this->actingAsStaff($hr)->get(route('hr.people.index', $query))->assertOk()->viewData('people')->items())->pluck('name')->all();

        $this->assertSame(['Gita Gulf'], $names(['q' => 'AE-0001']));
        $this->assertSame(['Gita Gulf'], $names(['q' => 'gita']));
        $this->assertSame(['Gita Gulf'], $names(['department_id' => $sales->id]));
        $this->assertSame(['Gita Gulf'], $names(['manager_id' => $this->inOman->id]));
        $this->assertSame(['Omar Oman'], $names(['country' => 'OM']));
        $this->assertSame(['Bilal Branch'], $names(['status' => 'probation']));
        $this->assertSame(['Omar Oman'], $names(['status' => 'leaving']));
        $this->assertSame(['Lena Left'], $names(['status' => 'left']));
        $this->assertNotContains('Lena Left', $names([]), 'People who left are not listed by default.');
        $this->assertSame(['Bilal Branch', 'Gita Gulf'], array_slice($names(['sort' => 'joined']), 0, 2), 'Newest joiner first.');
        $this->assertSame([], $names(['q' => '%']), 'A wildcard typed in the box is searched for as itself.');
    }

    public function test_a_country_manager_reads_the_directory_without_edit_links_and_staff_cannot_open_it(): void
    {
        $viewer = $this->viewer();

        $this->actingAsStaff($viewer)->get(route('hr.people.index'))->assertOk()
            ->assertSee('Gita Gulf')->assertDontSee('Omar Oman')->assertDontSee('Una Unplaced')
            ->assertSee(route('hr.people.file', $this->inGulf), false)
            ->assertDontSee(route('hr.index', ['person' => $this->inGulf->id]), false)
            ->assertSee('changes are made by their HR');

        $this->actingAsStaff($this->inGulf)->get(route('hr.people.index'))->assertForbidden();
        $this->actingAsStaff($this->inGulf)->get(route('hr.people.export'))->assertForbidden();

        $pages = array_column(app(HrPages::class)->for($viewer), 'route');
        foreach (['hr.people.index', 'hr.calendar.index', 'hr.reports.index', 'hr.attendance.index'] as $route) {
            $this->assertContains($route, $pages);
        }
        $this->assertNotContains('hr.organisation.index', $pages, 'A viewer gets no HR desk page that changes anything.');
        $this->assertNotContains('hr.people.index', array_column(app(HrPages::class)->for($this->inGulf), 'route'));
        $this->assertContains('hr.people.index', array_column(app(HrPages::class)->for($this->hr()), 'route'));
    }

    public function test_the_csv_file_holds_the_filtered_people_and_no_pay(): void
    {
        $hr = $this->hr(fn ($grant) => $grant->country('AE'));

        $response = $this->actingAsStaff($hr)->get(route('hr.people.export', ['q' => 'Gulf']))->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Name,"Employee no.",Email,Designation,Company,Country,Department,Grade,"Employment type",Manager,Joined,Status', $csv);
        $this->assertStringContainsString('"Gita Gulf",AE-0001', $csv);
        $this->assertStringNotContainsString('Bilal Branch', $csv);
        $this->assertStringNotContainsString('Omar Oman', $csv);
        $this->assertStringNotContainsString('Basic', $csv);

        $all = $this->actingAsStaff($hr)->get(route('hr.people.export'))->streamedContent();
        $this->assertStringContainsString('Bilal Branch', $all);
        $this->assertStringNotContainsString('Omar Oman', $all);
    }

    public function test_the_person_picker_offers_only_the_people_within_reach(): void
    {
        $hr = $this->hr(fn ($grant) => $grant->country('AE'));
        $search = fn (User $user, array $query) => $this->actingAsStaff($user)->getJson(route('hr.people.search', $query))->assertOk()->json('people');

        $this->assertSame(['Bilal Branch', 'Gita Gulf'], array_column($search($hr, ['q' => 'a']), 'name'));
        $this->assertSame([['id' => $this->inGulf->id, 'name' => 'Gita Gulf', 'employee_no' => 'AE-0001', 'company' => 'SAMPLE Gulf']], $search($hr, ['q' => 'AE-0001']));
        $this->assertSame([], $search($hr, ['q' => 'Omar']));

        // Anyone on staff picks any colleague by name for a buddy or a thank-you, and learns nothing else.
        $this->assertSame([['id' => $this->inOman->id, 'name' => 'Omar Oman']], $search($this->unplaced, ['q' => 'Omar', 'scope' => 'all']));
        $this->assertSame([], $search($this->unplaced, ['q' => 'OM-0001', 'scope' => 'all']), 'Names only: no searching by employee number.');
        $this->assertSame([], $search($this->unplaced, ['q' => 'Omar']), 'Without HR work the default scope finds nobody.');

        $viewer = $this->viewer();
        $this->assertSame([], $search($viewer, ['q' => 'Gita']));
        $this->assertSame(['Gita Gulf'], array_column($search($viewer, ['q' => 'Gita', 'scope' => 'visible']), 'name'));
        $this->assertSame([], $search($hr, ['q' => '']));
    }

    public function test_a_large_group_is_read_a_page_at_a_time_with_a_bounded_number_of_queries(): void
    {
        $hr = $this->hr();
        $this->addPeople(300);

        $directory = null;
        $directoryQueries = $this->queriesOf(function () use ($hr, &$directory): void {
            $directory = $this->actingAsStaff($hr)->get(route('hr.people.index'))->assertOk();
        });
        $this->assertCount(50, $directory->viewData('people')->items());
        $this->assertSame(50, substr_count($directory->getContent(), 'data-directory-row'));
        $this->assertSame(310, $directory->viewData('people')->total());
        $this->assertLessThan(60, $directoryQueries, 'The directory reads a page, not everyone.');

        // HR Centre has a fixed cost of its own (the menu, the person's own overview, the setup guide); what matters is
        // that it does not grow with the staff.
        $homeQueries = $this->queriesOf(fn () => $this->actingAsStaff($hr)->get(route('hr.index'))->assertOk()->assertSee('Headcount 310'));
        $this->assertLessThan(150, $homeQueries);
        $exportQueries = $this->queriesOf(fn () => $this->actingAsStaff($hr)->get(route('hr.people.export'))->streamedContent());
        $this->assertLessThan(60, $exportQueries, 'The CSV file is read in chunks with what each row needs.');

        $this->addPeople(100);
        $this->assertSame($homeQueries, $this->queriesOf(fn () => $this->actingAsStaff($hr)->get(route('hr.index'))->assertOk()->assertSee('Headcount 415')), 'A hundred more people cost HR Centre no query.');
        $this->assertSame($directoryQueries, $this->queriesOf(fn () => $this->actingAsStaff($hr)->get(route('hr.people.index'))->assertOk()), 'Nor the directory.');
    }

    /** Adds people spread over the three companies, a tenth of them with a probation ending soon, and five managers. */
    private function addPeople(int $count): void
    {
        $managers = User::factory()->count(5)->role(Role::Manager)->create();
        $people = User::factory()->count($count)->role(Role::Employee)->sequence(fn ($sequence) => ['reports_to_id' => $managers[$sequence->index % 5]->id])->create();
        EmployeeProfile::query()->insert($people->values()->map(fn (User $person, int $i): array => [
            'user_id' => $person->id,
            'company_id' => [$this->gulf->id, $this->gulfBranch->id, $this->oman->id][$i % 3],
            'employee_no' => 'BULK-'.$person->id,
            'joined_on' => '2026-0'.(1 + $i % 9).'-01',
            'probation_ends_on' => $i % 10 === 0 ? '2027-02-12' : null,
            'created_at' => now(), 'updated_at' => now(),
        ])->all());
    }

    /** The queries one request runs, once what is remembered between requests in a test is warm. */
    private function queriesOf(callable $request): int
    {
        $request();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }
}
