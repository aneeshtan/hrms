<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Travel\ExchangeRates;
use App\Hr\Travel\ExpenseClaims;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrExpenseClaim;
use App\Models\HrTravelRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Travel and expenses for a group of companies: the travel desk and claim approvals stay with the traveller's own HR. */
class TravelScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $omanHr;

    private User $viewer;

    private User $manager;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::Employee)->create(['name' => 'Omar Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->company($this->oman)->create();
        $this->viewer = User::factory()->role(Role::Manager)->create(['name' => 'Vera Viewer']);
        HrAccessGrant::factory()->holder($this->viewer)->country('OM')->viewer()->create();

        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->inGulf = $this->staffIn($this->gulf, 'Gulf Person');
        $this->inOman = $this->staffIn($this->oman, 'Oman Person');
    }

    public function test_country_hr_cannot_see_or_settle_another_countrys_claims(): void
    {
        $gulfClaim = HrExpenseClaim::factory()->create(['user_id' => $this->inGulf->id, 'title' => 'Gulf taxi', 'status' => HrExpenseClaim::WAITING_HR, 'submitted_at' => now()]);
        $omanClaim = HrExpenseClaim::factory()->create(['user_id' => $this->inOman->id, 'title' => 'Oman taxi', 'status' => HrExpenseClaim::WAITING_HR, 'submitted_at' => now()]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('Gulf taxi')->assertDontSee('Oman taxi');
        $this->actingAsStaff($this->groupHr)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('Gulf taxi')->assertSee('Oman taxi');

        $this->actingAsStaff($this->gulfHr)->get(route('hr.travel.claims.show', $gulfClaim))->assertOk();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.travel.claims.show', $omanClaim))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.travel.claims.settle', $omanClaim), ['method' => HrExpenseClaim::PAID_DIRECTLY, 'paid_on' => '2027-03-10'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.travel.claims.decline', $omanClaim), ['note' => 'No'])->assertForbidden();

        $claims = app(ExpenseClaims::class);
        $this->assertFalse($claims->canSettle($this->gulfHr, $omanClaim));
        $this->assertTrue($claims->canSettle($this->omanHr, $omanClaim));
        $this->assertTrue($claims->canSettle($this->groupHr, $omanClaim));
    }

    public function test_the_travel_desk_books_only_its_own_peoples_trips(): void
    {
        $omanTrip = HrTravelRequest::factory()->create(['user_id' => $this->inOman->id, 'city' => 'Muscat', 'country' => 'OM', 'starts_on' => '2027-04-01', 'ends_on' => '2027-04-02', 'status' => HrTravelRequest::APPROVED, 'submitted_at' => now()]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.travel.index'))->assertOk()->assertDontSee('Muscat');
        $this->actingAsStaff($this->gulfHr)->put(route('hr.travel.trips.book', $omanTrip), ['flight_reference' => 'X1'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.travel.trips.cancel', $omanTrip))->assertForbidden();
        $this->assertSame(HrTravelRequest::APPROVED, $omanTrip->fresh()->status);

        $this->actingAsStaff($this->omanHr)->put(route('hr.travel.trips.book', $omanTrip), ['flight_reference' => 'X1'])->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::BOOKED, $omanTrip->fresh()->status);
    }

    public function test_an_approved_trip_is_sent_to_the_travellers_own_hr_to_book(): void
    {
        Notification::fake();
        $this->inOman->forceFill(['reports_to_id' => $this->manager->id])->save();
        $trip = HrTravelRequest::factory()->create(['user_id' => $this->inOman->id, 'city' => 'Muscat', 'country' => 'OM', 'starts_on' => '2027-04-01', 'ends_on' => '2027-04-02', 'status' => HrTravelRequest::WAITING_MANAGER, 'submitted_at' => now()]);

        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');

        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
        Notification::assertSentTo([$this->omanHr, $this->groupHr], HrNotice::class);
        Notification::assertNotSentTo($this->gulfHr, HrNotice::class);
    }

    public function test_the_travel_policy_is_kept_by_group_hr(): void
    {
        $this->actingAsStaff($this->gulfHr)->put(route('hr.travel.policy'), ['zones' => [], 'bands' => [], 'rates' => []])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.travel.index'))->assertOk()->assertDontSee('Save the travel policy');
        $this->actingAsStaff($this->groupHr)->get(route('hr.travel.index'))->assertOk()->assertSee('Save the travel policy');
        $this->actingAsStaff($this->groupHr)->put(route('hr.travel.policy'), ['zones' => [], 'bands' => [], 'rates' => []])->assertSessionHas('hr_status');
    }

    public function test_a_viewer_gets_no_travel_desk(): void
    {
        HrExpenseClaim::factory()->create(['user_id' => $this->inOman->id, 'title' => 'Oman taxi', 'status' => HrExpenseClaim::WAITING_HR, 'submitted_at' => now()]);

        $this->actingAsStaff($this->viewer)->get(route('hr.travel.index'))->assertOk()->assertDontSee('Travel desk')->assertDontSee('Oman taxi');
    }

    public function test_another_deployment_can_bring_its_own_exchange_rates(): void
    {
        $this->assertSame(1.0, app(ExchangeRates::class)->rate('USD', 'USD'));
        $this->assertContains('USD', app(ExchangeRates::class)->currencies());

        $this->app->bind(ExchangeRates::class, fn (): ExchangeRates => new class implements ExchangeRates
        {
            public function rate(string $from, string $to, ?CarbonInterface $on = null): ?float
            {
                return $from === $to ? 1.0 : 2.0;
            }

            public function currencies(): array
            {
                return ['USD', 'XOF'];
            }

            public function label(): string
            {
                return 'SAMPLE rates';
            }
        });

        $this->assertSame(['OMR', 'USD', 'XOF'], ExpenseClaims::currencies('OMR'));
        $this->assertSame(['local' => 'OMR', 'rates' => ['OMR' => 1.0, 'USD' => 2.0, 'XOF' => 2.0], 'source' => 'SAMPLE rates'], app(ExpenseClaims::class)->conversion('OMR'));
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2025-01-01']);

        return $user;
    }
}
