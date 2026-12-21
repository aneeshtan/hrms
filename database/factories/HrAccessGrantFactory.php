<?php

namespace Database\Factories;

use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAccessGrant> */
class HrAccessGrantFactory extends Factory
{
    /** HR work over the whole group, without pay. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'capability' => HrAccessGrant::HR,
            'level' => HrAccessGrant::GROUP,
            'sees_pay' => false,
        ];
    }

    /** The person who holds the grant. */
    public function holder(User $user): static
    {
        return $this->state(['user_id' => $user->id]);
    }

    public function country(string $country): static
    {
        return $this->state(['level' => HrAccessGrant::COUNTRY, 'country' => strtoupper($country), 'company_id' => null]);
    }

    /** The company (or branch) and everything under it. */
    public function company(HrCompany $company): static
    {
        return $this->state(['level' => HrAccessGrant::COMPANY, 'company_id' => $company->id, 'country' => null]);
    }

    /** Reads only: a country or general manager. */
    public function viewer(): static
    {
        return $this->state(['capability' => HrAccessGrant::VIEWER]);
    }

    public function seesPay(): static
    {
        return $this->state(['sees_pay' => true]);
    }
}
