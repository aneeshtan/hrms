<?php

namespace Tests\Feature\Auth;

use App\Auth\Permissions;
use App\Auth\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermissionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_administrator_is_granted_every_known_permission_and_no_limit(): void
    {
        $administrator = User::factory()->role(Role::Administrator)->make();
        $permissions = $this->app->make(Permissions::class);

        $refused = array_filter($permissions->all(), fn (string $permission): bool => ! $permissions->userCan($administrator, $permission));

        $this->assertSame(Permissions::RESTRICTIONS, array_values($refused));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function permissionsEmployeesMustNotHave(): array
    {
        return [
            'manage HR' => ['manage_hr'],
            'manage team' => ['manage_team'],
            'manage roles' => ['manage_roles'],
        ];
    }

    #[DataProvider('permissionsEmployeesMustNotHave')]
    public function test_employee_is_refused_management_permissions(string $permission): void
    {
        $employee = User::factory()->role(Role::Employee)->make();

        $allowed = $this->app->make(Permissions::class)->userCan($employee, $permission);

        $this->assertFalse($allowed);
    }

    public function test_deactivated_administrator_is_refused(): void
    {
        $administrator = User::factory()->role(Role::Administrator)->inactive()->make();

        $allowed = $this->app->make(Permissions::class)->userCan($administrator, 'manage_team');

        $this->assertFalse($allowed);
    }

    public function test_unknown_actions_and_missing_users_are_refused(): void
    {
        $administrator = User::factory()->role(Role::Administrator)->make();
        $permissions = $this->app->make(Permissions::class);

        $this->assertFalse($permissions->allowsAction($administrator, 'drop_all_tables'));
        $this->assertFalse($permissions->allowsAction(null, 'get_dashboard'));
    }

    public function test_quality_control_follows_the_administrator_less_staff_accounts_and_roles(): void
    {
        $qualityControl = User::factory()->role(Role::QualityControl)->make();
        $permissions = $this->app->make(Permissions::class);

        $this->assertTrue($permissions->userCan($qualityControl, 'manage_hr'));
        $this->assertFalse($permissions->userCan($qualityControl, 'manage_team'));
        $this->assertFalse($permissions->userCan($qualityControl, 'manage_roles'));
    }

    public function test_gate_applies_the_role_matrix(): void
    {
        $administrator = User::factory()->role(Role::Administrator)->make();
        $employee = User::factory()->role(Role::Employee)->make();

        $this->assertTrue(Gate::forUser($administrator)->allows('manage_team'));
        $this->assertFalse(Gate::forUser($employee)->allows('manage_team'));
    }
}
