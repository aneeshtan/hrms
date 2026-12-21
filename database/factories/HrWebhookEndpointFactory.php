<?php

namespace Database\Factories;

use App\Hr\Integrations\WebhookEvents;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrWebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrWebhookEndpoint> */
class HrWebhookEndpointFactory extends Factory
{
    /** An active endpoint for the whole group that hears every event. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'SAMPLE ERP '.fake()->unique()->numberBetween(1, 99999),
            'url' => 'https://hooks.example.com/hr',
            'secret' => 'whsec_'.Str::random(40),
            'events' => array_keys(WebhookEvents::EVENTS),
            'data_level' => HrAccessGrant::GROUP,
            'is_active' => true,
        ];
    }

    /** @param  list<string>  $events */
    public function events(array $events): static
    {
        return $this->state(['events' => $events]);
    }

    /** Hears only about one company and its branches. */
    public function company(HrCompany $company): static
    {
        return $this->state(['data_level' => HrAccessGrant::COMPANY, 'data_company_id' => $company->id, 'data_country' => null]);
    }
}
