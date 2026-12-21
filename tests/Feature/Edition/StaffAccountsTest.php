<?php

namespace Tests\Feature\Edition;

use App\Auth\Role;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class StaffAccountsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Ada Admin']);
    }

    public function test_the_hr_edition_offers_its_four_roles(): void
    {
        $this->assertSame([Role::Administrator, Role::HumanResources, Role::Manager, Role::Employee], Role::offered());
        $this->assertSame('Employee', Role::Employee->label());
        $this->assertNotSame('', Role::Manager->accessSummary());
    }

    public function test_the_list_searches_and_pages_in_fifties(): void
    {
        User::factory()->count(55)->role(Role::Employee)->create();
        User::factory()->role(Role::Employee)->create(['name' => 'Zara Quill', 'email' => 'zara.quill@example.com']);

        $this->actingAsStaff($this->admin)->get(route('hr.accounts.index'))->assertOk()
            ->assertSee('Add a person')->assertSee('?page=2', false);

        $this->actingAsStaff($this->admin)->get(route('hr.accounts.index', ['q' => 'QUILL']))->assertOk()
            ->assertSee('Zara Quill')->assertDontSee(route('hr.accounts.edit', $this->admin).'"', false);

        $this->actingAsStaff($this->admin)->get(route('hr.accounts.index', ['q' => '%']))->assertOk()
            ->assertSee('Nobody matches that search.');
    }

    public function test_adding_a_person_shows_their_setup_link_once(): void
    {
        $response = $this->actingAsStaff($this->admin)->post(route('hr.accounts.store'), [
            'name' => 'Nina New', 'email' => 'Nina.New@Example.com', 'role' => Role::Employee->value,
        ]);

        $response->assertRedirect(route('hr.accounts.index'))->assertSessionHas('accounts.setup_url');
        $person = User::query()->where('email', 'nina.new@example.com')->sole();
        $this->assertSame(Role::Employee, $person->role);
        $this->assertTrue(AuditLog::query()->where('action', 'team_member_added')->where('entity_id', $person->id)->exists());

        $this->actingAsStaff($this->admin)->get(route('hr.accounts.index'))->assertSee('Setup link for Nina New')->assertSee('/setup/', false);
        $this->actingAsStaff($this->admin)->get(route('hr.accounts.index'))->assertDontSee('Setup link for Nina New');
    }

    public function test_roles_outside_the_four_are_not_offered(): void
    {
        $this->actingAsStaff($this->admin)->post(route('hr.accounts.store'), [
            'name' => 'Sal Sales', 'email' => 'sal@example.com', 'role' => Role::MachineService->value,
        ])->assertSessionHasErrors('role');

        $this->assertFalse(User::query()->where('email', 'sal@example.com')->exists());
    }

    public function test_role_department_and_manager_are_changed_through_the_team_services(): void
    {
        $person = User::factory()->role(Role::Employee)->create(['name' => 'Eli Staff']);
        $manager = User::factory()->role(Role::Manager)->create(['name' => 'Mo Manager']);

        $this->actingAsStaff($this->admin)->post(route('hr.accounts.departments.store'), ['name' => 'Warehouse'])->assertSessionHasNoErrors();
        $department = Department::query()->where('name', 'Warehouse')->sole();
        $this->actingAsStaff($this->admin)->put(route('hr.accounts.departments.update', $department), ['name' => 'Stores'])->assertSessionHasNoErrors();
        $this->assertSame('Stores', $department->refresh()->name);

        $this->actingAsStaff($this->admin)->get(route('hr.accounts.edit', $person))->assertOk()->assertSee('Mo Manager');

        $this->actingAsStaff($this->admin)->put(route('hr.accounts.update', $person), [
            'role' => Role::Manager->value, 'department_id' => $department->id, 'reports_to_id' => $manager->id,
        ])->assertRedirect(route('hr.accounts.edit', $person))->assertSessionHas('status');

        $person->refresh();
        $this->assertSame(Role::Manager, $person->role);
        $this->assertSame($department->id, $person->department_id);
        $this->assertSame($manager->id, (int) $person->reports_to_id);
        foreach (['team_member_role_changed', 'department_members_changed', 'reports_to_changed', 'department_created', 'department_updated'] as $action) {
            $this->assertTrue(AuditLog::query()->where('action', $action)->exists(), $action);
        }

        $this->actingAsStaff($this->admin)->put(route('hr.accounts.update', $manager), [
            'role' => Role::Manager->value, 'department_id' => null, 'reports_to_id' => $person->id,
        ])->assertSessionHas('error');
        $this->assertNull($manager->refresh()->reports_to_id);
    }

    public function test_disabling_signs_the_person_out_and_enabling_brings_them_back(): void
    {
        $person = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($this->admin)->from(route('hr.accounts.index'))->post(route('hr.accounts.disable', $person))->assertRedirect(route('hr.accounts.index'));
        $this->assertFalse($person->refresh()->is_active);
        $this->actingAsStaff($this->admin)->get(route('hr.accounts.index', ['status' => 'disabled']))->assertSee($person->name);

        $this->actingAsStaff($this->admin)->post(route('hr.accounts.enable', $person))->assertSessionHas('status');
        $this->assertTrue($person->refresh()->is_active);

        $this->actingAsStaff($this->admin)->post(route('hr.accounts.disable', $this->admin))->assertSessionHas('error');
        $this->assertTrue($this->admin->refresh()->is_active);
    }

    public function test_an_employee_reaches_their_own_hr_and_not_the_accounts_page(): void
    {
        $person = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($person)->get(route('hr.index'))->assertOk()->assertDontSee('Staff accounts');
        $this->actingAsStaff($person)->get(route('hr.accounts.index'))->assertForbidden();
        $this->actingAsStaff($person)->post(route('hr.accounts.store'), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'employee'])->assertForbidden();
        $this->actingAsStaff($this->admin)->get(route('hr.index'))->assertSee('Staff accounts');
    }
}
