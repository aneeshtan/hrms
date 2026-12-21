<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDenied;
use App\Hr\Travel\TravelPolicy;
use App\Hr\Travel\TravelRequests;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrExpenseClaim;
use App\Models\HrGrade;
use App\Models\HrTravelRate;
use App\Models\HrTravelRequest;
use App\Models\HrTravelZone;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Business trips: the 14-working-day rule, the approval route, the travel desk and the travel policy. */
class TravelRequestsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $head;

    private User $manager;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 1 February 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->head = User::factory()->role(Role::Employee)->create(['name' => 'Huda Head']);
        $department = Department::factory()->headedBy($this->head)->create(['name' => 'Sales']);
        $this->manager = User::factory()->role(Role::Employee)->inDepartment($department)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->inDepartment($department)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->inDepartment($department)->create(['name' => 'Omar Other']);
        $this->grade($this->person, 'G');
    }

    public function test_the_page_opens_on_what_is_in_progress_ten_at_a_time_and_leaves_out_what_is_finished(): void
    {
        foreach (range(1, 11) as $n) {
            HrExpenseClaim::factory()->create(['user_id' => $this->person->id, 'title' => 'Claim number '.$n, 'status' => HrExpenseClaim::WAITING_MANAGER, 'updated_at' => now()->subMinutes(20 - $n)]);
        }
        HrExpenseClaim::factory()->create(['user_id' => $this->person->id, 'title' => 'Paid already', 'status' => HrExpenseClaim::APPROVED, 'payment_method' => HrExpenseClaim::PAID_DIRECTLY, 'paid_on' => '2027-01-05']);
        HrExpenseClaim::factory()->create(['user_id' => $this->person->id, 'title' => 'Approved not paid', 'status' => HrExpenseClaim::APPROVED]);
        HrTravelRequest::factory()->create(['user_id' => $this->person->id, 'city' => 'Riyadh', 'status' => HrTravelRequest::CANCELLED]);

        $first = $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('In progress (12)')->assertSee('Page 1 of 2')->assertSee('Approved, waiting for payment')
            ->assertSee('Add trip')->assertSee('Claim another expense')->assertSee('data-hr-tabs="first"', false);
        // Most recently changed first: the two oldest wait on the second page.
        $pageOne = explode('id="tab-trip"', $first->getContent())[0];
        $this->assertStringContainsString('Claim number 11<', $pageOne);
        $this->assertStringNotContainsString('Claim number 1<', $pageOne);

        $pageTwo = explode('id="tab-trip"', $this->actingAsStaff($this->person)->get(route('hr.travel.index', ['page' => 2]))->assertOk()->assertSee('Page 2 of 2')->getContent())[0];
        $this->assertStringContainsString('Claim number 1<', $pageTwo);
        // Finished ones are only under My trips and claims.
        $content = $first->getContent();
        $inProgress = substr($content, strpos($content, 'id="in-progress"'), strpos($content, 'id="tab-trip"') - strpos($content, 'id="in-progress"'));
        $this->assertStringNotContainsString('Paid already', $inProgress);
        $this->assertStringNotContainsString('Riyadh', $inProgress);
    }

    public function test_a_trip_at_home_goes_to_the_manager_and_the_travel_desk_books_it(): void
    {
        $this->trip(['city' => 'Abu Dhabi', 'country' => 'ae', 'starts_on' => '2027-02-22', 'ends_on' => '2027-02-24', 'hotel_nights' => 2, 'advance_requested' => '150'])
            ->assertRedirect(route('hr.travel.index').'#in-progress')->assertSessionHas('hr_status');

        $trip = HrTravelRequest::query()->sole();
        $this->assertSame(HrTravelRequest::WAITING_MANAGER, $trip->status);
        $this->assertSame('AE', $trip->country);
        $this->assertFalse($trip->is_international);
        $this->assertFalse($trip->is_urgent);
        $this->assertSame('Zone 1: GCC', $trip->zone->name);
        $this->assertSame('150.00', $trip->advance_requested);
        $this->assertStringNotContainsString('150', (string) DB::table('hr_travel_requests')->value('advance_requested'));
        $bell = $this->manager->unreadNotifications()->sole();
        $this->assertSame(HrNotice::TRAVEL_WAITING, $bell->data['kind']);
        $this->assertSame('Trip to approve: Sami Staff to Abu Dhabi', $bell->data['title']);

        // Nobody approves their own trip; nobody else's manager approves it either.
        $this->actingAsStaff($this->person)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.decline', $trip))->assertSessionHasErrors('note');

        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status', 'Approved. The travel desk books it next.');
        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
        $this->assertSame(HrNotice::TRAVEL_DECIDED, $this->person->unreadNotifications()->sole()->data['kind']);
        $this->assertSame('Trip to book: Sami Staff to Abu Dhabi', $this->hr->unreadNotifications()->sole()->data['title']);

        $book = ['flight_reference' => 'EK 123 / ABC123', 'hotel_reference' => 'Hilton 7788', 'advance_paid' => '120'];
        $this->actingAsStaff($this->person)->put(route('hr.travel.trips.book', $trip), $book)->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.travel.index'))->assertOk()->assertSee('To book (1)')->assertSee('Abu Dhabi');
        $this->actingAsStaff($this->hr)->put(route('hr.travel.trips.book', $trip), $book)->assertSessionHas('hr_status');

        $trip->refresh();
        $this->assertSame(HrTravelRequest::BOOKED, $trip->status);
        $this->assertSame('120.00', $trip->advance_paid);
        $this->assertSame('EK 123 / ABC123', $trip->flight_reference);
        $booked = $this->person->unreadNotifications()->where('data->kind', HrNotice::TRAVEL_BOOKED)->sole();
        $this->assertSame('Your trip to Abu Dhabi is booked', $booked->data['title']);
        $this->assertStringContainsString('Flight: EK 123 / ABC123.', $booked->data['body']);

        // Band F–G in zone 1: $80 a day for three days, a $200 hotel cap for two nights.
        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('Per diem $80.00 × 3 days = <strong>$240.00</strong>', false)
            ->assertSee('Hotel up to $200.00 × 2 nights = <strong>$400.00</strong>', false)
            ->assertSee('Flight: EK 123 / ABC123')
            ->assertDontSee('Travel desk');
    }

    public function test_hr_changes_the_notice_a_trip_needs_and_the_form_offers_countries_by_name(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('Ask at least 14 working days before you leave')
            ->assertSee('<option value="GB" >United Kingdom</option>', false)
            ->assertDontSee('two-letter code');

        $this->trip(['country' => 'XX'])->assertSessionHasErrors('country');

        $this->actingAsStaff($this->person)->put(route('hr.travel.policy'), ['lead_working_days' => 5])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.travel.policy'), ['lead_working_days' => 5])->assertSessionHas('hr_status');

        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()->assertSee('Ask at least 5 working days before you leave');

        // Monday 1 February: Thursday 4 is 2 working days ahead, Friday 19 is 13.
        $this->trip(['starts_on' => '2027-02-04', 'ends_on' => '2027-02-05'])
            ->assertSessionHas('hr_error', 'Trips are asked for at least 5 working days before departure. This one is 2 working days ahead: say why it is urgent.');
        $this->trip(['starts_on' => '2027-02-19', 'ends_on' => '2027-02-20'])->assertSessionHas('hr_status');
        $this->assertFalse(HrTravelRequest::query()->sole()->is_urgent);
    }

    public function test_a_trip_asked_for_less_than_14_working_days_ahead_needs_an_urgent_reason_and_is_flagged(): void
    {
        // From Tuesday 2 to Thursday 18 February is 13 working days.
        $this->trip(['starts_on' => '2027-02-19', 'ends_on' => '2027-02-20'])
            ->assertSessionHas('hr_error', 'Trips are asked for at least 14 working days before departure. This one is 13 working days ahead: say why it is urgent.');
        $this->assertSame(0, HrTravelRequest::query()->count());

        $this->trip(['starts_on' => '2027-02-19', 'ends_on' => '2027-02-20', 'urgent_reason' => 'Customer audit moved forward'])->assertSessionHas('hr_status');
        $urgent = HrTravelRequest::query()->sole();
        $this->assertTrue($urgent->is_urgent);
        $this->assertSame('Customer audit moved forward', $urgent->urgent_reason);
        $this->assertStringContainsString('urgent', $this->manager->unreadNotifications()->sole()->data['body']);

        // Fourteen working days ahead is on time, and a reason is not needed.
        $this->trip(['starts_on' => '2027-02-20', 'ends_on' => '2027-02-21']);
        $this->assertFalse(HrTravelRequest::query()->latest('id')->first()->is_urgent);

        // A draft is held to the same rule when it is submitted.
        $this->trip(['starts_on' => '2027-02-10', 'ends_on' => '2027-02-11', 'action' => 'draft']);
        $draft = HrTravelRequest::query()->where('status', HrTravelRequest::DRAFT)->sole();
        $this->actingAsStaff($this->other)->post(route('hr.travel.trips.submit', $draft))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.travel.trips.submit', $draft))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->post(route('hr.travel.trips.submit', $draft), ['urgent_reason' => 'Trade fair'])->assertSessionHas('hr_status');
        $this->assertTrue($draft->fresh()->is_urgent);

        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertSee('from <strong>20 Feb 2027</strong>', false)->assertSee('Urgent: Customer audit moved forward');
    }

    public function test_a_trip_abroad_adds_the_department_head_after_the_manager(): void
    {
        $this->trip(['city' => 'London', 'country' => 'GB', 'flight_hours' => '7.5']);
        $trip = HrTravelRequest::query()->sole();
        $this->assertTrue($trip->is_international);

        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status', 'Approved. The trip goes to the department head next.');
        $trip->refresh();
        $this->assertSame(HrTravelRequest::WAITING_HEAD, $trip->status);
        $this->assertSame($this->manager->id, $trip->manager_approved_by);
        $this->assertSame('Trip to approve: Sami Staff to London', $this->head->unreadNotifications()->sole()->data['title']);

        // The head sees it waiting for them; a colleague does not see it at all.
        $this->actingAsStaff($this->head)->get(route('hr.travel.index'))->assertOk()->assertSee('To approve (1)')->assertSee('London');
        $this->actingAsStaff($this->other)->get(route('hr.travel.index'))->assertOk()->assertDontSee('London');

        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $trip->refresh();
        $this->assertSame(HrTravelRequest::APPROVED, $trip->status);
        $this->assertSame($this->head->id, $trip->head_approved_by);
    }

    public function test_hr_who_stands_in_for_the_manager_does_not_also_approve_as_the_head(): void
    {
        $this->trip(['city' => 'London', 'country' => 'GB', 'flight_hours' => '7.5']);
        $trip = HrTravelRequest::query()->sole();
        $secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);

        $this->actingAsStaff($this->hr)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $trip->refresh();
        $this->assertSame(HrTravelRequest::WAITING_HEAD, $trip->status);
        $this->assertSame($this->hr->id, $trip->manager_approved_by);

        $this->assertFalse(app(TravelRequests::class)->canDecide($this->hr, $trip));
        $this->actingAsStaff($this->hr)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
        $this->assertSame(HrTravelRequest::WAITING_HEAD, $trip->fresh()->status);

        try {
            app(TravelRequests::class)->approve($trip, $this->hr, false);
            $this->fail('The manager-step approver approved the head step too.');
        } catch (LeaveDenied $denied) {
            $this->assertSame('You approved this trip at the manager step. Someone else approves it next.', $denied->getMessage());
        }

        // Another HR person may stand in for the head; the head may approve.
        $this->assertTrue(app(TravelRequests::class)->canDecide($secondHr, $trip));
        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip))->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
    }

    public function test_hr_never_approves_or_books_their_own_trip(): void
    {
        $this->grade($this->hr, 'C');
        $this->actingAsStaff($this->hr)->post(route('hr.travel.trips.store'), $this->input(['city' => 'Muscat', 'country' => 'OM']));
        $trip = HrTravelRequest::query()->sole();

        $this->actingAsStaff($this->hr)->post(route('hr.travel.trips.approve', $trip))->assertForbidden();
        $this->assertSame(HrTravelRequest::WAITING_MANAGER, $trip->fresh()->status);

        $trip->update(['status' => HrTravelRequest::APPROVED]);
        $this->actingAsStaff($this->hr)->put(route('hr.travel.trips.book', $trip), ['flight_reference' => 'X'])
            ->assertSessionHas('hr_error', 'Someone else on the travel desk books your own trip.');
        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
    }

    public function test_entitlement_follows_the_zone_and_grade_band(): void
    {
        // A fresh policy each time: the grades are read once per instance.
        $entitlement = function (string $grade, array $trip): array {
            $person = User::factory()->create();
            $this->grade($person, $grade);
            $request = new HrTravelRequest(['travel_class' => 'economy', 'hotel_nights' => 0, ...$trip]);
            $request->setRelation('user', $person->load('employeeProfile'));

            return app(TravelPolicy::class)->entitlement($request);
        };

        // Band H–K in zone 3, five days and four nights, a 7.5-hour flight: business.
        $london = $entitlement('J', ['country' => 'GB', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-05', 'hotel_nights' => 4, 'flight_hours' => '7.5']);
        $this->assertSame(130.0, $london['per_diem_rate']);
        $this->assertSame(650.0, $london['per_diem_total']);
        $this->assertSame(300.0, $london['hotel_cap']);
        $this->assertSame(1200.0, $london['hotel_total']);
        $this->assertSame('business', $london['class']);
        $this->assertFalse($london['above']);

        // The same band on a 5-hour flight flies economy.
        $this->assertSame('economy', $entitlement('J', ['country' => 'GB', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01', 'flight_hours' => '5'])['class']);

        // Band A–E in zone 2, three days and two nights.
        $mumbai = $entitlement('C', ['country' => 'IN', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-03', 'hotel_nights' => 2]);
        $this->assertSame(150.0, $mumbai['per_diem_total']);
        $this->assertSame(240.0, $mumbai['hotel_total']);

        // A country no zone lists falls in "Other countries"; band F–G there is $80 and $200.
        $brazil = $entitlement('F', ['country' => 'BR', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-02', 'hotel_nights' => 1]);
        $this->assertSame('Other countries', $brazil['zone']->name);
        $this->assertSame(160.0, $brazil['per_diem_total']);
        $this->assertSame(200.0, $brazil['hotel_total']);

        // Without a grade there is no figure, and the class allowed is economy.
        $person = User::factory()->create();
        $noGrade = new HrTravelRequest(['country' => 'GB', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-01', 'travel_class' => 'business', 'hotel_nights' => 0]);
        $noGrade->setRelation('user', $person->load('employeeProfile'));
        $result = app(TravelPolicy::class)->entitlement($noGrade);
        $this->assertNull($result['per_diem_total']);
        $this->assertSame('Their grade is in no band of the travel policy.', $result['missing']);
        $this->assertTrue($result['above']);
    }

    public function test_a_class_above_the_policy_is_flagged_and_needs_the_heads_explicit_approval(): void
    {
        // Band F–G on a short flight at home flies economy; business is above that.
        $this->trip(['city' => 'Riyadh', 'country' => 'SA', 'travel_class' => 'business', 'flight_hours' => '2']);
        $trip = HrTravelRequest::query()->sole();
        $this->assertTrue($trip->class_above_entitlement);

        $this->actingAsStaff($this->manager)->get(route('hr.travel.index'))->assertSee('Business asked for: above the policy, needs the department head');
        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.approve', $trip));
        $this->assertSame(HrTravelRequest::WAITING_HEAD, $trip->fresh()->status);

        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip))
            ->assertSessionHas('hr_error', 'The class asked for is above the travel policy. Tick the box to approve it explicitly, or decline the trip.');
        $this->assertSame(HrTravelRequest::WAITING_HEAD, $trip->fresh()->status);

        $this->actingAsStaff($this->head)->post(route('hr.travel.trips.approve', $trip), ['confirm_class' => '1'])->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::APPROVED, $trip->fresh()->status);
    }

    public function test_a_declined_trip_tells_the_person_why(): void
    {
        $this->trip();
        $trip = HrTravelRequest::query()->sole();

        $this->actingAsStaff($this->manager)->post(route('hr.travel.trips.decline', $trip), ['note' => 'Use a video call'])->assertSessionHas('hr_status');
        $this->assertSame(HrTravelRequest::DECLINED, $trip->fresh()->status);
        $bell = $this->person->unreadNotifications()->sole();
        $this->assertSame(HrNotice::TRAVEL_DECIDED, $bell->data['kind']);
        $this->assertSame('Use a video call', $bell->data['body']);

        $this->actingAsStaff($this->other)->post(route('hr.travel.trips.cancel', $trip))->assertForbidden();
    }

    public function test_hr_edits_the_policy_and_an_edited_row_is_no_longer_an_example(): void
    {
        $zone = HrTravelZone::query()->where('name', 'Zone 1: GCC')->sole();
        $rate = HrTravelRate::query()->where('hr_travel_zone_id', $zone->id)->whereHas('band', fn ($q) => $q->where('name', 'F–G'))->sole();
        $this->assertTrue($rate->is_example);

        $update = ['rates' => [$zone->id => [$rate->hr_travel_band_id => ['per_diem' => '90', 'hotel_cap' => '210']]]];
        $this->actingAsStaff($this->person)->put(route('hr.travel.policy'), $update)->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.travel.policy'), $update)->assertSessionHas('hr_status', 'The travel policy is saved.');

        $rate->refresh();
        $this->assertSame('90.00', $rate->per_diem);
        $this->assertSame('210.00', $rate->hotel_cap);
        $this->assertFalse($rate->is_example);
        $this->assertSame(11, HrTravelRate::query()->where('is_example', true)->count());

        // Countries are two-letter codes; a new zone is added when it has a name.
        $this->actingAsStaff($this->hr)->put(route('hr.travel.policy'), ['zones' => [$zone->id => ['name' => 'GCC', 'countries' => 'AE, Saudi']]])->assertSessionHas('hr_error');
        $this->assertSame('Zone 1: GCC', $zone->fresh()->name);
        $this->actingAsStaff($this->hr)->put(route('hr.travel.policy'), ['zones' => [
            $zone->id => ['name' => 'GCC', 'countries' => 'ae sa om qa bh kw', 'secondment_daily_rate' => '40'],
            'new' => ['name' => 'North Africa', 'countries' => 'MA, TN', 'secondment_daily_rate' => '30'],
        ]])->assertSessionHas('hr_status');
        $zone->refresh();
        $this->assertSame('GCC', $zone->name);
        $this->assertSame('AE,SA,OM,QA,BH,KW', $zone->countries);
        $this->assertFalse($zone->is_example);
        $this->assertSame('North Africa', app(TravelPolicy::class)->zoneFor('ma')->name);
    }

    public function test_money_typed_with_thousands_separators_is_saved_as_a_number(): void
    {
        $zone = HrTravelZone::query()->orderBy('position')->firstOrFail();
        $rate = HrTravelRate::query()->where('hr_travel_zone_id', $zone->id)->firstOrFail();

        $this->actingAsStaff($this->hr)->put(route('hr.travel.policy'), [
            'zones' => [$zone->id => ['name' => $zone->name, 'countries' => $zone->countries, 'secondment_daily_rate' => '1,250.50']],
            'rates' => [$zone->id => [$rate->hr_travel_band_id => ['per_diem' => '1,200', 'hotel_cap' => '$2,450.00']]],
            '_money' => ["zones[{$zone->id}][secondment_daily_rate]", "rates[{$zone->id}][{$rate->hr_travel_band_id}][per_diem]", "rates[{$zone->id}][{$rate->hr_travel_band_id}][hotel_cap]"],
        ])->assertSessionHas('hr_status', 'The travel policy is saved.');

        $this->assertSame('1250.50', $zone->fresh()->secondment_daily_rate);
        $this->assertSame('1200.00', $rate->fresh()->per_diem);
        $this->assertSame('2450.00', $rate->fresh()->hotel_cap);

        $this->actingAsStaff($this->hr)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('value="1,200.00"', false)->assertSee('value="2,450.00"', false)->assertSee('inputmode="decimal"', false);

        $this->trip(['advance_requested' => '2,500', '_money' => ['advance_requested']])->assertSessionHasNoErrors();
        $this->assertSame('2500.00', HrTravelRequest::query()->latest('id')->firstOrFail()->advance_requested);
    }

    public function test_the_page_shows_each_person_their_part(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('Travel &amp; expenses', false)->assertSee('My trips')->assertSee('Other expenses')
            ->assertDontSee('Travel policy')->assertDontSee('To approve');

        $this->actingAsStaff($this->hr)->get(route('hr.travel.index'))->assertOk()
            ->assertSee('Travel desk')->assertSee('Travel policy')->assertSee('example — replace with the travel policy')
            ->assertSee('Zone 1: GCC')->assertSee('H–K');
    }

    /** @param  array<string, mixed>  $overrides */
    private function trip(array $overrides = []): TestResponse
    {
        return $this->actingAsStaff($this->person)->post(route('hr.travel.trips.store'), $this->input($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'purpose' => 'Customer visit',
            'city' => 'Dubai',
            'country' => 'AE',
            'starts_on' => '2027-02-22',
            'ends_on' => '2027-02-24',
            'travel_class' => 'economy',
            'hotel_nights' => 2,
            'action' => 'submit',
            ...$overrides,
        ];
    }

    private function grade(User $person, string $code): void
    {
        $grade = HrGrade::query()->firstOrCreate(['code' => $code], ['name' => 'Grade '.$code]);
        EmployeeProfile::factory()->create(['user_id' => $person->id, 'grade_id' => $grade->id]);
    }
}
