<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Assets\Assets;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAsset;
use App\Models\HrAssetEvent;
use App\Models\HrCompany;
use App\Models\HrSeparation;
use App\Models\HrSettlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Company assets: HR of a company adds, issues, takes back and writes off its assets with their history; the person
 * sees what they hold without its value; a leaver's settlement waits for their assets unless HR overrides with a reason.
 */
class AssetsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $secondHr;

    private User $gulfHr;

    private User $manager;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE', 'currency' => 'AED']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Sam Second']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);

        $this->inGulf = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Gulf']);
        EmployeeProfile::factory()->create(['user_id' => $this->inGulf->id, 'company_id' => $this->gulf->id, 'joined_on' => '2024-03-03']);
        $this->inOman = User::factory()->role(Role::Employee)->create(['name' => 'Rami Oman']);
        EmployeeProfile::factory()->create(['user_id' => $this->inOman->id, 'company_id' => $this->oman->id, 'joined_on' => '2024-03-03']);
    }

    public function test_hr_adds_issues_and_takes_back_an_asset_keeping_its_history(): void
    {
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.store'), [
            'company_id' => $this->gulf->id, 'kind' => 'Laptop', 'tag' => 'lt-0042', 'serial' => 'SN123', 'description' => 'Dell Latitude', 'value' => '1450', 'condition' => 'new',
        ])->assertSessionHas('hr_status');
        $asset = HrAsset::query()->sole();
        $this->assertSame(['LT-0042', HrAsset::IN_STOCK, '1450.00', 'USD'], [$asset->tag, $asset->status, $asset->value, $asset->currency]);

        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.store'), ['company_id' => $this->gulf->id, 'kind' => 'Laptop', 'tag' => 'LT-0042'])
            ->assertSessionHas('hr_error', 'Another asset of that company already has the tag LT-0042.');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.store'), ['company_id' => $this->gulf->id, 'kind' => 'Spaceship', 'tag' => 'X1'])
            ->assertSessionHas('hr_error', 'Choose a kind of asset from the list.');

        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.issue', $asset), ['user_id' => $this->inGulf->id, 'on' => '2027-02-01', 'condition' => 'new'])->assertSessionHas('hr_status');
        $this->assertSame([HrAsset::ISSUED, $this->inGulf->id], [$asset->fresh()->status, $asset->fresh()->holder_id]);
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.issue', $asset), ['user_id' => $this->manager->id, 'on' => '2027-02-01', 'condition' => 'good'])->assertForbidden();

        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.return', $asset), ['on' => '2027-02-02', 'condition' => 'damaged', 'note' => 'Cracked screen'])->assertSessionHas('hr_status');
        $this->assertSame([HrAsset::IN_STOCK, null, 'damaged'], [$asset->fresh()->status, $asset->fresh()->holder_id, $asset->fresh()->condition]);

        $this->assertSame(['added', 'issued', 'returned'], HrAssetEvent::query()->orderBy('id')->pluck('event')->all());
        $this->assertSame($this->inGulf->id, HrAssetEvent::query()->where('event', 'returned')->value('user_id'));
        foreach (['hr_asset_added', 'hr_asset_issued', 'hr_asset_returned'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'entity_id' => (string) $asset->id]);
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'hr_asset_added', 'after' => json_encode(['value' => '1450.00'])]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.assets.index', ['asset' => $asset->id]))->assertOk()
            ->assertSee('Laptop LT-0042')->assertSee('Cracked screen')->assertSee('$1,450.00')->assertSee('Issue it to someone');
    }

    public function test_the_person_sees_what_they_hold_on_their_file_without_its_value(): void
    {
        $asset = HrAsset::factory()->in($this->gulf)->create(['tag' => 'PH-7', 'kind' => 'Phone', 'value' => '4321.77', 'currency' => 'USD']);
        app(Assets::class)->issue($asset, $this->inGulf, '2027-01-10', 'good', null, $this->groupHr);

        $this->actingAsStaff($this->inGulf)->get(route('hr.people.file', $this->inGulf))->assertOk()
            ->assertSee('Company assets (1)')->assertSee('PH-7')->assertDontSee('4321')->assertDontSee('4,321')->assertSee('Hand these back to HR');
        $this->actingAsStaff($this->manager)->get(route('hr.people.file', $this->inGulf))->assertOk()->assertSee('PH-7')->assertDontSee('4,321');
        $this->actingAsStaff($this->inGulf)->get(route('hr.organisation.assets.index'))->assertForbidden();
    }

    public function test_country_hr_works_only_with_the_assets_and_people_of_their_companies(): void
    {
        $omanAsset = HrAsset::factory()->in($this->oman)->create(['tag' => 'OM-1']);
        $gulfAsset = HrAsset::factory()->in($this->gulf)->create(['tag' => 'AE-1']);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.assets.index'))->assertOk()->assertSee('AE-1')->assertDontSee('OM-1');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.organisation.assets.index', ['asset' => $omanAsset->id]))->assertOk()->assertDontSee('OM-1');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.store'), ['company_id' => $this->oman->id, 'kind' => 'Laptop', 'tag' => 'X'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.issue', $omanAsset), ['user_id' => $this->inOman->id, 'on' => '2027-02-01', 'condition' => 'good'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.issue', $gulfAsset), ['user_id' => $this->inOman->id, 'on' => '2027-02-01', 'condition' => 'good'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.organisation.assets.write-off', $omanAsset), ['outcome' => 'lost', 'on' => '2027-02-01', 'reason' => 'x'])->assertForbidden();

        // The kinds are the group's.
        $this->actingAsStaff($this->gulfHr)->put(route('hr.organisation.assets.kinds'), ['kinds' => "Laptop\nDrone"])->assertForbidden();
        $this->actingAsStaff($this->groupHr)->put(route('hr.organisation.assets.kinds'), ['kinds' => "Laptop\n\nDrone\nLaptop"])->assertSessionHas('hr_status');
        $this->assertSame(['Laptop', 'Drone'], app(Assets::class)->kinds());
    }

    public function test_lost_and_written_off_need_a_reason_and_free_the_holder(): void
    {
        $asset = HrAsset::factory()->in($this->gulf)->create(['tag' => 'SIM-3', 'kind' => 'SIM']);
        app(Assets::class)->issue($asset, $this->inGulf, '2027-01-10', 'good', null, $this->groupHr);

        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.write-off', $asset), ['outcome' => 'lost', 'on' => '2027-02-01'])->assertSessionHasErrors('reason');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.write-off', $asset), ['outcome' => 'lost', 'on' => '2027-02-01', 'reason' => 'Phone stolen'])->assertSessionHas('hr_status');
        $this->assertSame([HrAsset::LOST, null], [$asset->fresh()->status, $asset->fresh()->holder_id]);
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.write-off', $asset), ['outcome' => 'written_off', 'on' => '2027-02-02', 'reason' => 'Not found'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.issue', $asset), ['user_id' => $this->inGulf->id, 'on' => '2027-02-01', 'condition' => 'good'])
            ->assertSessionHas('hr_error', 'SIM-3 is written off, so it cannot be issued. Take it back first.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_asset_lost', 'entity_id' => (string) $asset->id]);
    }

    public function test_hr_does_not_take_back_or_write_off_an_asset_they_hold_themselves(): void
    {
        $asset = HrAsset::factory()->in($this->gulf)->create(['tag' => 'LT-9', 'kind' => 'Laptop']);
        app(Assets::class)->issue($asset, $this->groupHr, '2027-01-10', 'good', null, $this->secondHr);

        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.return', $asset), ['on' => '2027-02-01', 'condition' => 'good'])
            ->assertSessionHas('hr_error', 'You hold LT-9, so someone else in HR records it returned.');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.write-off', $asset), ['outcome' => 'lost', 'on' => '2027-02-01', 'reason' => 'Lost it'])
            ->assertSessionHas('hr_error', 'You hold LT-9, so someone else in HR records it lost or written off.');
        $this->assertSame([HrAsset::ISSUED, $this->groupHr->id], [$asset->fresh()->status, $asset->fresh()->holder_id]);

        $this->actingAsStaff($this->secondHr)->post(route('hr.organisation.assets.return', $asset), ['on' => '2027-02-01', 'condition' => 'good'])->assertSessionHas('hr_status');
        $this->assertSame([HrAsset::IN_STOCK, null], [$asset->fresh()->status, $asset->fresh()->holder_id]);
    }

    public function test_hr_finds_assets_still_held_by_leavers(): void
    {
        $kept = HrAsset::factory()->in($this->gulf)->create(['tag' => 'KEPT-1']);
        $out = HrAsset::factory()->in($this->gulf)->create(['tag' => 'OUT-1']);
        app(Assets::class)->issue($kept, $this->inGulf, '2027-01-10', 'good', null, $this->groupHr);
        $stayer = User::factory()->role(Role::Employee)->create(['name' => 'Stay Put']);
        EmployeeProfile::factory()->create(['user_id' => $stayer->id, 'company_id' => $this->gulf->id]);
        app(Assets::class)->issue($out, $stayer, '2027-01-10', 'good', null, $this->groupHr);
        $this->inGulf->employeeProfile()->update(['left_on' => '2027-02-20']);

        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.assets.index', ['show' => 'leavers']))->assertOk()
            ->assertSee('KEPT-1')->assertDontSee('OUT-1')->assertSee('Leaver');
        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.assets.index', ['q' => 'stay']))->assertOk()
            ->assertSee('OUT-1')->assertDontSee('KEPT-1');
    }

    public function test_a_settlement_waits_for_the_leavers_assets_unless_hr_overrides_with_a_reason(): void
    {
        EmployeePay::factory()->create(['user_id' => $this->inGulf->id, 'currency' => 'AED']);
        $asset = HrAsset::factory()->in($this->gulf)->create(['tag' => 'LT-9', 'kind' => 'Laptop']);
        app(Assets::class)->issue($asset, $this->inGulf, '2027-01-10', 'good', null, $this->groupHr);
        $separation = HrSeparation::factory()->accepted('2027-03-02')->create(['user_id' => $this->inGulf->id, 'decided_by' => $this->groupHr->id]);
        $this->inGulf->employeeProfile()->update(['left_on' => '2027-03-02']);

        $this->actingAsStaff($this->groupHr)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('1 still out')->assertSee('LT-9');
        $this->actingAsStaff($this->groupHr)->post(route('hr.exits.settlement.calculate', $separation))->assertSessionHas('hr_status');
        $this->assertSame(1, HrSettlement::query()->count());

        $this->actingAsStaff($this->secondHr)->post(route('hr.exits.settlement.finalise', $separation))
            ->assertSessionHas('hr_error', 'Sami Gulf still holds 1 company asset: Laptop LT-9. Record it returned or written off on Assets, or record an override with a reason on this page.');
        $this->assertSame(HrSettlement::DRAFT, HrSettlement::query()->sole()->status);

        // Only HR who looks after the leaver overrides, and only with a reason.
        $omanHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($omanHr)->country('OM')->create();
        $this->actingAsStaff($omanHr)->post(route('hr.exits.assets-override', $separation), ['reason' => 'x'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.exits.assets-override', $separation), [])->assertSessionHasErrors('reason');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.exits.assets-override', $separation), ['reason' => 'Cost deducted from the settlement'])->assertSessionHas('hr_status');
        $this->assertDatabaseHas('audit_logs', ['action' => 'hr_exit_asset_override', 'entity_id' => (string) $separation->id]);

        $this->actingAsStaff($this->groupHr)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('Cleared without them by Aisha Gulf')->assertSee('Cost deducted from the settlement');
        $this->actingAsStaff($this->secondHr)->post(route('hr.exits.settlement.finalise', $separation))->assertSessionHas('hr_status');
        $this->assertSame(HrSettlement::FINALISED, HrSettlement::query()->sole()->status);
    }

    public function test_returned_assets_clear_the_exit_without_an_override(): void
    {
        EmployeePay::factory()->create(['user_id' => $this->inGulf->id, 'currency' => 'AED']);
        $asset = HrAsset::factory()->in($this->gulf)->create(['tag' => 'AC-1', 'kind' => 'Access card']);
        app(Assets::class)->issue($asset, $this->inGulf, '2027-01-10', 'good', null, $this->groupHr);
        $separation = HrSeparation::factory()->accepted('2027-03-02')->create(['user_id' => $this->inGulf->id, 'decided_by' => $this->groupHr->id]);
        $this->actingAsStaff($this->groupHr)->post(route('hr.exits.settlement.calculate', $separation));

        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.assets.return', $asset), ['on' => '2027-02-02', 'condition' => 'good'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.exits.assets-override', $separation), ['reason' => 'x'])
            ->assertSessionHas('hr_error', 'Sami Gulf holds no company assets, so there is nothing to override.');
        $this->actingAsStaff($this->secondHr)->post(route('hr.exits.settlement.finalise', $separation))->assertSessionHas('hr_status');
    }
}
