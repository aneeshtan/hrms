<?php

namespace Database\Factories;

use App\Hr\Integrations\ApiClients;
use App\Models\HrAccessGrant;
use App\Models\HrApiClient;
use App\Models\HrCompany;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrApiClient> */
class HrApiClientFactory extends Factory
{
    /**
     * A client for the whole group that reads people. The plain token is not known: issue one through ApiClients
     * when a test calls the API.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'SAMPLE Payroll '.fake()->unique()->numberBetween(1, 99999),
            'token_hash' => hash('sha256', Str::random(48)),
            'token_prefix' => 'hrk_'.Str::random(8),
            'scopes' => [ApiClients::READ_PEOPLE],
            'data_level' => HrAccessGrant::GROUP,
        ];
    }

    /** @param  list<string>  $scopes */
    public function scopes(array $scopes): static
    {
        return $this->state(['scopes' => $scopes]);
    }

    /** Limited to one company and its branches. */
    public function company(HrCompany $company): static
    {
        return $this->state(['data_level' => HrAccessGrant::COMPANY, 'data_company_id' => $company->id, 'data_country' => null]);
    }

    public function revoked(): static
    {
        return $this->state(['revoked_at' => now()]);
    }
}
