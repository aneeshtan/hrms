<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrPages;
use App\Hr\LeaveDesk;
use App\Hr\World\Gazetteer;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The world map of the group's people: only HR for the whole group and administrators open it, everyone on staff
 * today is placed at the city of their company or branch, and approved leave and trips say who is away.
 */
class WorldMapTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $dubai;

    private HrCompany $muscat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dubai = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'city' => 'Dubai', 'timezone' => 'Asia/Dubai']);
        $this->muscat = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM', 'city' => 'Muscat', 'timezone' => 'Asia/Muscat']);
    }

    /** @param  array<string, mixed>  $file */
    private function staffIn(?HrCompany $company, string $name, array $file = [], Role $role = Role::Employee): User
    {
        $user = User::factory()->role($role)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company?->id] + $file);

        return $user;
    }

    private function groupHr(): User
    {
        return User::factory()->role(Role::HumanResources)->create(['name' => 'SAMPLE Group HR']);
    }

    /** @return array<string, mixed> */
    private function snapshotFor(User $viewer): array
    {
        return $this->actingAsStaff($viewer)->getJson(route('hr.world.people'))->assertOk()->json('data');
    }

    public function test_only_hr_for_the_whole_group_and_administrators_open_the_map(): void
    {
        $countryHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($countryHr)->country('AE')->create();
        $companyHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($companyHr)->company($this->dubai)->create();
        $viewer = User::factory()->role(Role::Manager)->create();
        HrAccessGrant::factory()->holder($viewer)->viewer()->create();
        $employee = $this->staffIn($this->dubai, 'SAMPLE Employee');

        foreach ([$countryHr, $companyHr, $viewer, $employee] as $refused) {
            $this->actingAsStaff($refused)->get(route('hr.world.index'))->assertNotFound();
            $this->actingAsStaff($refused)->getJson(route('hr.world.people'))->assertNotFound();
            $this->assertNotContains('hr.world.index', array_column(app(HrPages::class)->for($refused), 'route'));
        }

        foreach ([$this->groupHr(), User::factory()->role(Role::Administrator)->create()] as $allowed) {
            $this->actingAsStaff($allowed)->get(route('hr.world.index'))->assertOk()->assertSee('World map')->assertSee('SAMPLE Employee');
            $this->actingAsStaff($allowed)->getJson(route('hr.world.people'))->assertOk();
            $this->assertContains('hr.world.index', array_column(app(HrPages::class)->for($allowed), 'route'));
        }
    }

    public function test_people_are_placed_at_the_city_of_their_company_or_branch(): void
    {
        $branch = HrCompany::factory()->branchOf($this->dubai)->create(['name' => 'SAMPLE Gulf Jebel Ali', 'city' => 'Jebel Ali']);
        $sameCity = HrCompany::factory()->create(['name' => 'SAMPLE Gulf Trading', 'country' => 'AE', 'city' => 'dubai']);
        $noCity = HrCompany::factory()->create(['name' => 'SAMPLE Germany', 'country' => 'DE', 'city' => null]);
        $department = Department::factory()->create(['name' => 'SAMPLE Finance']);

        $inDubai = $this->staffIn($this->dubai, 'SAMPLE Dana Dubai', ['designation' => 'Accountant', 'employment_type' => 'consultant', 'gender' => 'female', 'nationality' => 'Indian']);
        $inDubai->forceFill(['department_id' => $department->id])->save();
        $this->staffIn($sameCity, 'SAMPLE Farid Trading');
        $this->staffIn($branch, 'SAMPLE Jamal Jebel');
        $this->staffIn($noCity, 'SAMPLE Greta Germany');
        $this->staffIn(null, 'SAMPLE Una Unplaced');
        $this->staffIn($this->muscat, 'SAMPLE Left Long Ago')->forceFill(['is_active' => false])->save();

        $data = $this->snapshotFor($this->groupHr());
        $sites = collect($data['sites'])->keyBy('key');
        $people = collect($data['people'])->keyBy('name');

        $this->assertEqualsCanonicalizing(['AE:Dubai', 'AE:Jabal Ali', 'DE:Berlin'], $sites->keys()->all(), 'Only cities with someone in them, and one for two companies in a city.');
        $this->assertEqualsWithDelta(25.23, $sites['AE:Dubai']['lat'], 0.05);
        $this->assertEqualsWithDelta(55.28, $sites['AE:Dubai']['lng'], 0.05);
        $this->assertSame('United Arab Emirates', $sites['AE:Dubai']['country_name']);
        $this->assertSame('Asia/Dubai', $sites['AE:Dubai']['timezone']);
        $this->assertTrue($sites['AE:Jabal Ali']['exact'], 'A spelling within two letters still finds the city.');
        $this->assertFalse($sites['DE:Berlin']['exact'], 'A company with no city is shown at the capital and says so.');

        $this->assertSame('AE:Dubai', $people['SAMPLE Dana Dubai']['site']);
        $this->assertSame('AE:Dubai', $people['SAMPLE Farid Trading']['site']);
        $this->assertSame(['Accountant', 'consultant', 'female', 'Indian', $department->id, 'base'], [
            $people['SAMPLE Dana Dubai']['title'], $people['SAMPLE Dana Dubai']['type'], $people['SAMPLE Dana Dubai']['gender'],
            $people['SAMPLE Dana Dubai']['nationality'], $people['SAMPLE Dana Dubai']['department_id'], $people['SAMPLE Dana Dubai']['today'],
        ]);
        $this->assertFalse($people->has('SAMPLE Una Unplaced'));
        $this->assertFalse($people->has('SAMPLE Left Long Ago'));
        $this->assertSame(2, $data['unplaced'], 'The person with no company, and the group HR viewer.');
        $this->assertSame(['SAMPLE Finance'], array_column($data['departments'], 'name'));
        $this->assertNotContains('SAMPLE Oman', array_column($data['companies'], 'name'), 'A company with nobody in it is not offered as a filter.');
    }

    public function test_approved_leave_and_trips_say_who_is_away_today(): void
    {
        $today = LeaveDesk::today();
        $onLeave = $this->staffIn($this->dubai, 'SAMPLE Lina Leave');
        $asked = $this->staffIn($this->dubai, 'SAMPLE Wael Waiting');
        $travelling = $this->staffIn($this->muscat, 'SAMPLE Tariq Travel');
        $planning = $this->staffIn($this->muscat, 'SAMPLE Dalia Draft');
        $back = $this->staffIn($this->muscat, 'SAMPLE Basma Back');

        $span = ['starts_on' => $today->subDay()->toDateString(), 'ends_on' => $today->addDays(2)->toDateString()];
        LeaveRequest::factory()->approved()->create(['user_id' => $onLeave->id] + $span);
        LeaveRequest::factory()->create(['user_id' => $asked->id] + $span);
        HrTravelRequest::factory()->booked()->create(['user_id' => $travelling->id, 'city' => 'Singapore', 'country' => 'SG', 'is_international' => true] + $span);
        HrTravelRequest::factory()->create(['user_id' => $planning->id, 'city' => 'Singapore', 'country' => 'SG'] + $span);
        HrTravelRequest::factory()->booked()->create(['user_id' => $back->id, 'city' => 'Mumbai', 'country' => 'IN', 'starts_on' => $today->subDays(9)->toDateString(), 'ends_on' => $today->subDays(6)->toDateString()]);

        $people = collect($this->snapshotFor($this->groupHr())['people'])->keyBy('name');

        $this->assertSame(['leave', $span['ends_on']], [$people['SAMPLE Lina Leave']['today'], $people['SAMPLE Lina Leave']['until']]);
        $this->assertSame('base', $people['SAMPLE Wael Waiting']['today'], 'Leave still waiting for a decision is not leave.');
        $this->assertSame('travel', $people['SAMPLE Tariq Travel']['today']);
        $this->assertSame(['Singapore', 'SG', 'Singapore'], [$people['SAMPLE Tariq Travel']['trip']['city'], $people['SAMPLE Tariq Travel']['trip']['country'], $people['SAMPLE Tariq Travel']['trip']['country_name']]);
        $this->assertEqualsWithDelta(1.3, $people['SAMPLE Tariq Travel']['trip']['lat'], 0.2);
        $this->assertEqualsWithDelta(103.85, $people['SAMPLE Tariq Travel']['trip']['lng'], 0.2);
        $this->assertSame('base', $people['SAMPLE Dalia Draft']['today'], 'A trip not yet approved draws no route.');
        $this->assertSame('base', $people['SAMPLE Basma Back']['today'], 'A trip that ended is over.');
    }

    public function test_the_page_offers_the_filters_of_the_people_on_it(): void
    {
        $this->staffIn($this->dubai, 'SAMPLE Dana Dubai', ['gender' => 'female', 'nationality' => 'Indian']);
        $this->staffIn($this->muscat, 'SAMPLE Omar Oman', ['gender' => 'male', 'nationality' => 'Omani', 'employment_type' => 'labour']);

        $this->actingAsStaff($this->groupHr())->get(route('hr.world.index'))->assertOk()
            ->assertSee('<option value="AE">United Arab Emirates</option>', false)
            ->assertSee('<option value="OM">Oman</option>', false)
            ->assertSee('<option value="'.$this->dubai->id.'">SAMPLE Gulf</option>', false)
            ->assertSee('<option value="labour">Labour</option>', false)
            ->assertSee('<option value="Omani">Omani</option>', false)
            ->assertSee('<option value="travel">Travelling</option>', false)
            ->assertSee(route('hr.world.people'), false)
            ->assertSee('assets/js/vendor/world-globe.min.js', false)
            ->assertSee('Download this view');
    }

    public function test_the_gazetteer_finds_a_city_however_it_is_typed_and_falls_back_to_the_capital(): void
    {
        $gazetteer = app(Gazetteer::class);

        $this->assertSame('Dubai', $gazetteer->locate('ae', '  DUBAI ')['place']);
        $this->assertSame('São Paulo', $gazetteer->locate('BR', 'Sao Paulo')['place']);
        $this->assertTrue($gazetteer->locate('DE', 'München')['exact']);
        $this->assertSame(['London', false], [$gazetteer->locate('GB', 'Nowhereville')['place'], $gazetteer->locate('GB', 'Nowhereville')['exact']]);
        $this->assertNull($gazetteer->locate('ZZ', 'Dubai'));
        $this->assertNull($gazetteer->locate(null, null));
    }

    public function test_the_map_files_are_in_the_project(): void
    {
        foreach (['earth-2048.jpg', 'earth-5400.jpg', 'borders.json', 'lights.json'] as $file) {
            $this->assertFileExists(public_path('assets/world/'.$file));
        }

        $this->assertFileExists(public_path('assets/js/vendor/world-globe.min.js'));
    }
}
