<?php

namespace App\Auth;

use App\Models\User;

/**
 * The role permission matrix (config/permissions.php) with the overrides stored in settings.
 */
final class Permissions
{
    /**
     * Permissions that narrow what a role sees instead of adding to it. "*" never includes them, and an administrator
     * never holds them, so a restriction always has to be switched on for a role by name.
     */
    public const RESTRICTIONS = [];

    /** @var list<string>|null */
    private ?array $all = null;

    /**
     * @param  array<string, list<string>>  $matrix  Permissions by role value; "*" grants everything.
     * @param  array<string, string>  $actions  Required permission by portal action.
     * @param  list<string>  $unassigned  Permissions no role holds by default, so they can be switched on per role.
     */
    public function __construct(
        private readonly array $matrix,
        private readonly array $actions,
        private readonly RolePermissionOverrides $overrides,
        private readonly array $unassigned = [],
    ) {}

    /**
     * An administrator always holds every permission, team management included, whatever the stored overrides say:
     * the administrator role is the one that cannot be edited on the Roles & permissions page.
     */
    public static function isAlwaysGranted(Role|string $role, string $permission): bool
    {
        return self::isAdministrator($role) && ! self::isRestriction($permission);
    }

    /** An administrator is never limited: a restriction stays off for that role whatever the stored overrides say. */
    public static function isAlwaysDenied(Role|string $role, string $permission): bool
    {
        return self::isAdministrator($role) && self::isRestriction($permission);
    }

    public static function isRestriction(string $permission): bool
    {
        return in_array($permission, self::RESTRICTIONS, true);
    }

    private static function isAdministrator(Role|string $role): bool
    {
        return ($role instanceof Role ? $role->value : $role) === Role::Administrator->value;
    }

    /**
     * Whether the config grants the permission. "*" grants everything but restrictions, and a "!permission" entry beside
     * it takes that one permission back out, so a role can follow the administrator's access less a few switches.
     */
    public function configured(Role $role, string $permission): bool
    {
        $granted = $this->matrix[$role->value] ?? [];

        if (in_array('!'.$permission, $granted, true)) {
            return false;
        }

        return in_array($permission, $granted, true) || (in_array('*', $granted, true) && ! self::isRestriction($permission));
    }

    public function roleHas(Role $role, string $permission): bool
    {
        if (self::isAlwaysGranted($role, $permission)) {
            return true;
        }
        if (self::isAlwaysDenied($role, $permission)) {
            return false;
        }

        return $this->overrides->grant($role, $permission) ?? $this->configured($role, $permission);
    }

    public function userCan(User $user, string $permission): bool
    {
        return $user->is_active && $user->role instanceof Role && $this->roleHas($user->role, $permission);
    }

    public function isPermission(string $ability): bool
    {
        return in_array($ability, $this->all(), true);
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->all ??= array_values(array_unique(array_filter(
            array_merge(array_merge(...array_values($this->matrix)), array_values($this->actions), $this->unassigned),
            fn (string $entry): bool => $entry !== '*' && ! str_starts_with($entry, '!'),
        )));
    }

    public function permissionForAction(string $action): ?string
    {
        return $this->actions[$action] ?? null;
    }

    public function allowsAction(?User $user, string $action): bool
    {
        $permission = $this->permissionForAction($action);

        return $user !== null && $permission !== null && $this->userCan($user, $permission);
    }
}
