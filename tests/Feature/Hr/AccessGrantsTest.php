<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrAccess;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** The HR access section of the Organisation page: group HR hands out and takes back who looks after what. */
class AccessGrantsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $otherGroupHr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->otherGroupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana Group']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sara Sales']);
        EmployeeProfile::query()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id]);
    }

    /** @return array<string, mixed> */
    private function entry(User $holder, array $changes = []): array
    {
        return ['user_id' => $holder->id, 'capability' => HrAccessGrant::HR, 'level' => HrAccessGrant::COUNTRY, 'country' => 'AE', ...$changes];
    }

    private function access(): HrAccess
    {
        return app(HrAccess::class);
    }

    public function test_group_hr_adds_entries_and_the_page_lists_them_with_the_rule_explained(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('HR access (0)')
            ->assertSee('Someone who does HR and has no entry here looks after the whole group.')
            ->assertSee('Adding an entry limits that person to what their entries name')
            ->assertSee('Looking after the whole group with no entry: Gina Group, Hana Group.');

        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.access.store'), $this->entry($this->person, ['sees_pay' => 1]))
            ->assertRedirect(route('hr.organisation.index').'#hr-access')
            ->assertSessionHas('hr_status', 'Sara Sales now has HR work over: Country AE.');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.access.store'), $this->entry($this->otherGroupHr, ['capability' => HrAccessGrant::VIEWER, 'level' => HrAccessGrant::COMPANY, 'country' => null, 'company_id' => $this->oman->id]))
            ->assertSessionHas('hr_status', 'Hana Group now has a read-only view over: SAMPLE Oman.');

        $grant = HrAccessGrant::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame([HrAccessGrant::HR, HrAccessGrant::COUNTRY, 'AE', null, true, $this->groupHr->id], [$grant->capability, $grant->level, $grant->country, $grant->company_id, $grant->sees_pay, $grant->created_by]);
        $this->assertTrue($this->access()->managesPerson($this->person->fresh(), $this->person->fresh()));
        $this->assertSame(2, AuditLog::query()->where('action', 'hr_access_granted')->count());

        $this->actingAsStaff($this->groupHr)->get(route('hr.organisation.index'))->assertOk()
            ->assertSee('HR access (2)')
            ->assertSeeInOrder(['Hana Group', 'Reads only', 'SAMPLE Oman', 'No', 'Gina Group', 'Sara Sales', 'HR', 'Country AE', 'Yes', 'Gina Group']);
    }

    public function test_entries_are_checked_before_they_are_added(): void
    {
        $add = fn (array $input) => $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.access.store'), $input);

        $add($this->entry($this->person, ['country' => 'ZZ']))->assertSessionHas('hr_error', 'Choose a country that one of your companies is in.');
        $add($this->entry($this->person, ['level' => HrAccessGrant::COMPANY, 'country' => null]))->assertSessionHasErrors('company_id');
        $add($this->entry($this->person, ['level' => HrAccessGrant::COMPANY, 'country' => null, 'company_id' => 999999]))->assertSessionHas('hr_error', 'Choose the company or branch.');
        $add($this->entry($this->person, ['level' => 'planet']))->assertSessionHasErrors('level');
        $add($this->entry($this->person, ['capability' => 'owner']))->assertSessionHasErrors('capability');

        $gone = User::factory()->role(Role::Employee)->create(['name' => 'Gone Person', 'is_active' => false]);
        $add($this->entry($gone))->assertSessionHas('hr_error', 'Gone Person is not active staff.');

        $add($this->entry($this->person))->assertSessionHas('hr_status');
        $add($this->entry($this->person, ['country' => 'ae']))->assertSessionHas('hr_error', 'Sara Sales already has this entry.');
        $this->assertSame(1, HrAccessGrant::query()->count());
    }

    public function test_only_group_hr_hands_out_access(): void
    {
        $countryHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($countryHr)->country('AE')->create();
        $grant = HrAccessGrant::factory()->holder($this->person)->country('AE')->create();

        $this->actingAsStaff($countryHr)->get(route('hr.organisation.index'))->assertOk()->assertDontSee('HR access (');
        $this->actingAsStaff($countryHr)->post(route('hr.organisation.access.store'), $this->entry($countryHr, ['level' => HrAccessGrant::GROUP, 'country' => null]))->assertForbidden();
        $this->actingAsStaff($countryHr)->delete(route('hr.organisation.access.destroy', $grant))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.organisation.access.store'), $this->entry($this->person))->assertForbidden();
        $this->assertSame(2, HrAccessGrant::query()->count());
    }

    public function test_removing_an_entry_is_audited_and_never_widens_or_strands_group_hr(): void
    {
        // Someone whose role does HR would look after the whole group again once their last entry went.
        $countryHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        $countryGrant = HrAccessGrant::factory()->holder($countryHr)->country('AE')->create();
        $this->actingAsStaff($this->groupHr)->delete(route('hr.organisation.access.destroy', $countryGrant))
            ->assertSessionHas('hr_error', 'This is Aisha Gulf\'s last entry, and their role does HR, so removing it would let them look after the whole group. Add their new entry first, or change their role on Team.');
        HrAccessGrant::factory()->holder($countryHr)->country('OM')->create();
        $this->actingAsStaff($this->groupHr)->delete(route('hr.organisation.access.destroy', $countryGrant))
            ->assertSessionHas('hr_status', 'Aisha Gulf\'s entry for Country AE is removed.');
        $this->assertModelMissing($countryGrant);
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_access_revoked')->count());

        // Someone whose role does not do HR loses their last entry and with it HR.
        $salesGrant = HrAccessGrant::factory()->holder($this->person)->country('AE')->create();
        $this->actingAsStaff($this->groupHr)->delete(route('hr.organisation.access.destroy', $salesGrant))->assertSessionHas('hr_status');
        $this->assertFalse($this->access()->manages($this->person));

        // Your own whole-group entry stays.
        $own = HrAccessGrant::factory()->holder($this->groupHr)->create();
        $this->actingAsStaff($this->groupHr)->delete(route('hr.organisation.access.destroy', $own))
            ->assertSessionHas('hr_error', 'You cannot remove your own whole-group HR entry. Ask another person who does HR for the whole group.');
        $this->assertModelExists($own);
    }

    public function test_nobody_but_administrators_is_never_left_looking_after_the_whole_group(): void
    {
        $this->otherGroupHr->update(['is_active' => false]);

        // Gina is the last whole-group HR person: narrowing her to one country is refused.
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.access.store'), $this->entry($this->groupHr))
            ->assertSessionHas('hr_error', 'That would leave nobody but administrators looking after the whole group. Give someone else whole-group HR first.');
        $this->assertSame(0, HrAccessGrant::query()->count());
        $this->assertTrue($this->access()->managesGroup($this->groupHr));

        // With someone else over the whole group, she may.
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.access.store'), $this->entry($this->person, ['level' => HrAccessGrant::GROUP, 'country' => null]))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->groupHr)->post(route('hr.organisation.access.store'), $this->entry($this->groupHr))->assertSessionHas('hr_status');
        $this->assertFalse($this->access()->managesGroup($this->groupHr));
        $this->assertTrue($this->access()->managesGroup($this->person));
    }
}
