<?php

namespace App\Auth;

use App\Models\User;
use App\Settings\SettingsStore;

/**
 * Differences from the configured role matrix. A missing entry means the config still applies.
 *
 * @phpstan-type OverrideMap array<string, array<string, bool>>
 */
final class RolePermissionOverrides
{
    public const KEY = 'role_permission_overrides';

    /** @var OverrideMap|null */
    private ?array $cached = null;

    public function __construct(private readonly SettingsStore $settings) {}

    public function grant(Role $role, string $permission): ?bool
    {
        $value = $this->all()[$role->value][$permission] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * Store a change only when it differs from the configured matrix.
     */
    public function set(Role $role, string $permission, bool $granted, bool $matchesDefault, User $actor): void
    {
        $overrides = $this->all();

        if ($matchesDefault) {
            unset($overrides[$role->value][$permission]);

            if (($overrides[$role->value] ?? []) === []) {
                unset($overrides[$role->value]);
            }
        } else {
            $overrides[$role->value][$permission] = $granted;
        }

        ksort($overrides);

        foreach ($overrides as &$permissions) {
            ksort($permissions);
        }
        unset($permissions);

        $this->settings->set(self::KEY, $overrides, $actor);
        $this->cached = $overrides;
    }

    /**
     * @return OverrideMap
     */
    private function all(): array
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        $stored = $this->settings->get(self::KEY, []);

        if (! is_array($stored)) {
            return $this->cached = [];
        }

        $overrides = [];

        foreach ($stored as $role => $permissions) {
            if (! is_string($role) || Role::tryFrom($role) === null || Role::tryFrom($role)?->isMachine() === true || ! is_array($permissions)) {
                continue;
            }

            foreach ($permissions as $permission => $granted) {
                if (! is_string($permission) || ! is_bool($granted)) {
                    continue;
                }

                $overrides[$role][$permission] = $granted;
            }
        }

        return $this->cached = $overrides;
    }
}
