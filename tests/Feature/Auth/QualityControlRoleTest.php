<?php

namespace Tests\Feature\Auth;

use App\Auth\Permissions;
use App\Auth\Role;
use App\Auth\RolePermissionOverrides;
use App\Models\User;
use App\Team\TeamActionDenied;
use App\Team\TeamMembers;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Quality Control (QC) holds the administrator's permissions to check everyone's work, but cannot change access:
 * no staff account management and no role changes.
 */
class QualityControlRoleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_quality_control_holds_every_permission_but_team_management_and_roles(): void
    {
        $qualityControl = User::factory()->role(Role::QualityControl)->make();
        $permissions = $this->app->make(Permissions::class);

        $refused = array_values(array_filter($permissions->all(), fn (string $permission): bool => ! $permissions->userCan($qualityControl, $permission)));
        sort($refused);

        $this->assertSame(['manage_roles', 'manage_team', ...Permissions::RESTRICTIONS], $refused);
    }

    public function test_exclusions_are_not_listed_as_permissions(): void
    {
        $all = $this->app->make(Permissions::class)->all();

        $this->assertEmpty(array_filter($all, fn (string $permission): bool => str_starts_with($permission, '!')));
        $this->assertContains('manage_team', $all);
    }

    public function test_quality_control_cannot_add_staff_accounts(): void
    {
        $qualityControl = User::factory()->role(Role::QualityControl)->create();

        $this->actingAsStaff($qualityControl)->post(route('hr.accounts.store'), [
            'name' => 'New Person',
            'email' => 'new.person@example.com',
            'role' => Role::Employee->value,
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);
    }

    public function test_only_an_administrator_can_give_the_quality_control_role(): void
    {
        $team = $this->app->make(TeamMembers::class);
        $administrator = User::factory()->role(Role::Administrator)->create();
        $this->app->make(RolePermissionOverrides::class)->set(Role::HumanResources, 'manage_team', true, false, $administrator);
        $hr = User::factory()->role(Role::HumanResources)->create();
        $colleague = User::factory()->role(Role::Employee)->create();

        try {
            $team->changeRole($colleague, Role::QualityControl, $hr);
            $this->fail('HR who manages staff accounts made a colleague Quality Control.');
        } catch (TeamActionDenied $e) {
            $this->assertSame(TeamMembers::ADMINISTRATOR_ROLE_DENIED, $e->getMessage());
        }

        $team->changeRole($colleague, Role::QualityControl, User::factory()->role(Role::Administrator)->create());

        $this->assertSame(Role::QualityControl, $colleague->refresh()->role);
    }

    public function test_an_administrator_can_switch_a_quality_control_permission_off(): void
    {
        $administrator = User::factory()->role(Role::Administrator)->create();
        $this->app->make(RolePermissionOverrides::class)->set(Role::QualityControl, 'manage_hr', false, false, $administrator);

        $this->assertFalse($this->app->make(Permissions::class)->roleHas(Role::QualityControl, 'manage_hr'));
    }
}
