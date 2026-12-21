<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveStatus;
use App\Hr\Office\SiteLiveOffice;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrThanks;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Edition\HrEditionTest;
use Tests\TestCase;

/**
 * Today on one site of the Live office: who is in, late, gone, on leave, travelling or not in yet, from
 * the door scanner and the HR records, on the site's own clock, with no sales content, and kept apart per site.
 */
class HrLiveOfficeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $muscat;

    private HrCompany $london;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hr.brand' => HrEditionTest::acmeBrand()]);
        // Wednesday 6 January 2027, 11:00 in Muscat (UTC+4).
        $this->travelTo(CarbonImmutable::parse('2027-01-06 07:00:00', 'UTC'));

        $this->muscat = HrCompany::factory()->create(['name' => 'SAMPLE Muscat', 'country' => 'OM', 'timezone' => 'Asia/Muscat', 'work_pattern' => 'sun_thu']);
        $this->london = HrCompany::factory()->create(['name' => 'SAMPLE London', 'country' => 'GB', 'timezone' => 'Europe/London']);
        $this->hr = User::factory()->role(Role::HumanResources)->create();
    }

    private function staffIn(HrCompany $company, string $name, array $profile = []): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2024-03-01', ...$profile]);

        return $user;
    }

    private function scan(User $person, ?string $in, ?string $out = null, string $day = '2027-01-06'): void
    {
        HrAttendanceDay::factory()->create(['user_id' => $person->id, 'work_date' => $day, 'first_in' => $in, 'last_out' => $out]);
    }

    /** @return array<string, array<string, mixed>> The people of the snapshot by name. */
    private function people(array $data): array
    {
        return array_column($data['people'], null, 'name');
    }

    public function test_each_person_is_shown_as_the_hr_records_say_on_the_sites_own_clock(): void
    {
        $onTime = $this->staffIn($this->muscat, 'SAMPLE On time');
        $late = $this->staffIn($this->muscat, 'SAMPLE Late');
        $gone = $this->staffIn($this->muscat, 'SAMPLE Gone');
        $onLeave = $this->staffIn($this->muscat, 'SAMPLE On leave');
        $away = $this->staffIn($this->muscat, 'SAMPLE Travelling');
        $notIn = $this->staffIn($this->muscat, 'SAMPLE Not in');
        $later = $this->staffIn($this->muscat, 'SAMPLE Later');
        $fresh = $this->staffIn($this->muscat, 'SAMPLE New joiner', ['joined_on' => '2027-01-03', 'date_of_birth' => '1990-01-06']);

        $this->scan($onTime, '08:52:00');
        $this->scan($late, '09:41:00');
        $this->scan($gone, '08:30:00', '10:15:00');
        $this->scan($later, '13:05:00', '17:00:00');
        $this->scan($fresh, '09:00:00', '18:00:00');
        LeaveRequest::factory()->approved()->create(['user_id' => $onLeave->id, 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-07', 'status' => LeaveStatus::Approved]);
        HrTravelRequest::factory()->booked()->create(['user_id' => $away->id, 'starts_on' => '2027-01-04', 'ends_on' => '2027-01-08']);
        HrThanks::factory()->create(['from_user_id' => $late->id, 'to_user_id' => $onTime->id, 'value' => 'One team']);

        $data = $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', $this->muscat->id))->assertOk()->json('data');
        $people = $this->people($data);

        $this->assertSame('hr', $data['mode']);
        $this->assertSame('2027-01-06', $data['date']);
        $this->assertSame('Asia/Muscat', $data['timezone']);
        $this->assertSame(11 * 60, $data['now_minutes']);
        $this->assertTrue($data['working_day']);

        $this->assertSame('in', $people['SAMPLE On time']['state']);
        $this->assertFalse($people['SAMPLE On time']['started_late']);
        $this->assertSame(['One team'], $people['SAMPLE On time']['hr']['thanks']);
        $this->assertSame('in', $people['SAMPLE Late']['state']);
        $this->assertTrue($people['SAMPLE Late']['started_late'], 'In after the 09:00 start and its 15 minutes of grace.');
        $this->assertSame('gone', $people['SAMPLE Gone']['state']);
        $this->assertSame('10:15', $people['SAMPLE Gone']['hr']['out']);
        $this->assertSame('leave', $people['SAMPLE On leave']['state']);
        $this->assertSame('trip', $people['SAMPLE Travelling']['state']);
        $this->assertSame('not_in', $people['SAMPLE Not in']['state']);
        $this->assertSame('not_in', $people['SAMPLE Later']['state'], 'A scan later than the site\'s clock has not happened yet.');
        $this->assertNull($people['SAMPLE Later']['hr']['in']);
        $this->assertSame('in', $people['SAMPLE New joiner']['state'], 'A scan-out later than now is not counted yet either.');
        $this->assertTrue($people['SAMPLE New joiner']['hr']['new']);
        $this->assertTrue($people['SAMPLE New joiner']['hr']['birthday']);

        $this->assertSame(['in' => 3, 'late' => 1, 'left' => 1, 'leave' => 1, 'trip' => 1, 'not_in' => 2, 'not_started' => 0, 'new' => 1, 'birthdays' => 1, 'anniversaries' => 0, 'thanked' => 1], $data['summary']);
        $this->assertSame(8, $data['headcount']);
        $this->assertSame(8, count(array_filter(array_column($data['people'], 'seat_id'))), 'Everyone is seated on the starter plan.');
    }

    public function test_the_snapshot_holds_only_hr_content(): void
    {
        $this->staffIn($this->muscat, 'SAMPLE Person');

        $response = $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', $this->muscat->id))->assertOk();
        $data = $response->json('data');

        foreach (['money', 'target', 'usual', 'attention', 'customers', 'quiet_accounts', 'totals', 'email_split', 'invoices_imported_at'] as $block) {
            $this->assertArrayNotHasKey($block, $data, $block);
        }
        foreach (['counts', 'money', 'mood', 'timeline', 'wins', 'first_action_at', 'target_pct'] as $field) {
            $this->assertArrayNotHasKey($field, $data['people'][0], $field);
        }
        foreach (['customer', 'Dubai', 'Example Company', 'quote'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $response->getContent(), $word);
        }
    }

    public function test_a_weekend_at_the_site_is_not_a_working_day_so_nobody_is_late_or_missing(): void
    {
        // Friday 8 January 2027: a weekend day in a Sunday to Thursday week.
        $this->travelTo(CarbonImmutable::parse('2027-01-08 07:00:00', 'UTC'));
        $person = $this->staffIn($this->muscat, 'SAMPLE Person');
        $this->scan($person, '10:30:00', null, '2027-01-08');
        $this->staffIn($this->muscat, 'SAMPLE At home');

        $data = $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', $this->muscat->id))->assertOk()->json('data');
        $people = $this->people($data);

        $this->assertFalse($data['working_day']);
        $this->assertSame('in', $people['SAMPLE Person']['state']);
        $this->assertFalse($people['SAMPLE Person']['started_late']);
        $this->assertSame('off', $people['SAMPLE At home']['state']);
        $this->assertSame(0, $data['summary']['not_in']);
    }

    public function test_a_past_day_is_a_record_and_a_day_too_far_back_is_refused(): void
    {
        $person = $this->staffIn($this->muscat, 'SAMPLE Person');
        $this->scan($person, '08:10:00', '17:20:00', '2027-01-05');

        $data = $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', ['company' => $this->muscat->id, 'date' => '2027-01-05']))->assertOk()->json('data');

        $this->assertFalse($data['live']);
        $this->assertSame('gone', $this->people($data)['SAMPLE Person']['state']);
        $this->assertSame('08:10', $this->people($data)['SAMPLE Person']['hr']['in']);
        $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', ['company' => $this->muscat->id, 'date' => '2026-10-01']))->assertUnprocessable();
        $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', ['company' => $this->muscat->id, 'date' => '2027-01-07']))->assertUnprocessable();
    }

    public function test_snapshots_are_kept_per_site_and_never_show_one_sites_people_on_another(): void
    {
        $this->staffIn($this->muscat, 'SAMPLE Muscat person');
        $this->staffIn($this->london, 'SAMPLE London person');
        $londonHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($londonHr)->country('GB')->create();

        $muscat = $this->actingAsStaff($this->hr)->getJson(route('hr.office.today', $this->muscat->id))->assertOk();
        $this->assertTrue(Cache::has(SiteLiveOffice::cacheKey($this->muscat->id, null)));
        $this->assertFalse(Cache::has(SiteLiveOffice::cacheKey($this->london->id, null)));

        $london = $this->actingAsStaff($londonHr)->getJson(route('hr.office.today', $this->london->id))->assertOk();
        $london->assertSee('SAMPLE London person')->assertDontSee('SAMPLE Muscat person');
        $muscat->assertSee('SAMPLE Muscat person')->assertDontSee('SAMPLE London person');
        $this->assertSame('Europe/London', $london->json('data.timezone'));

        $this->actingAsStaff($londonHr)->getJson(route('hr.office.today', $this->muscat->id))->assertForbidden();
    }

    public function test_a_large_site_lists_its_seated_people_and_only_some_of_the_rest_by_name(): void
    {
        $people = User::factory()->count(140)->role(Role::Employee)->create();
        foreach ($people as $person) {
            EmployeeProfile::query()->create(['user_id' => $person->id, 'company_id' => $this->london->id]);
        }

        $data = app(SiteLiveOffice::class)->snapshot($this->london);
        $seated = count(array_filter(array_column($data['people'], 'seat_id')));

        $this->assertSame(140, $data['headcount']);
        $this->assertSame(140 - $seated, $data['unseated_total']);
        $this->assertGreaterThan(100, $seated);
        $this->assertLessThanOrEqual($seated + SiteLiveOffice::UNSEATED_LISTED, count($data['people']));
    }

    public function test_the_page_carries_the_hr_mode_and_a_note_in_plain_words(): void
    {
        $this->actingAsStaff($this->hr)->get(route('hr.office.index', ['company' => $this->muscat->id]))
            ->assertOk()
            ->assertSee('data-mode="hr"', false)
            ->assertSee('data-brand="Acme"', false)
            ->assertSee('first door scan of the day')
            ->assertSee('nothing here tracks location')
            ->assertDontSee('lo-money', false)
            ->assertDontSee('lo-customers', false)
            ->assertDontSee('lo-attention', false)
            ->assertDontSee('Dubai');
    }
}
