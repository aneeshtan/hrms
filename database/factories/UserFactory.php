<?php

namespace Database\Factories;

use App\Auth\Role;
use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * Authenticator secret given to factory users, so tests can generate valid codes.
     */
    public const TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * A staff member who has completed setup: password "password" and a confirmed authenticator.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'role' => Role::Employee,
            'is_active' => true,
            'password_changed_at' => now(),
            'two_factor_secret' => self::TWO_FACTOR_SECRET,
            'two_factor_confirmed_at' => now(),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function role(Role $role): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => $role,
        ]);
    }

    /** Reports to $manager, who then decides this person's leave. */
    public function reportsTo(User $manager): static
    {
        return $this->state(fn (array $attributes) => [
            'reports_to_id' => $manager->id,
        ]);
    }

    /** Placed in $department. */
    public function inDepartment(Department $department): static
    {
        return $this->state(fn (array $attributes) => [
            'department_id' => $department->id,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }

    /**
     * A person who has not yet used their setup link: no password and no authenticator.
     */
    public function pendingSetup(): static
    {
        return $this->state(fn (array $attributes) => [
            'password' => null,
            'password_changed_at' => null,
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }
}
