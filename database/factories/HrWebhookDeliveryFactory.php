<?php

namespace Database\Factories;

use App\Models\HrWebhookDelivery;
use App\Models\HrWebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrWebhookDelivery> */
class HrWebhookDeliveryFactory extends Factory
{
    /** A test event waiting to be sent. @return array<string, mixed> */
    public function definition(): array
    {
        $id = (string) Str::uuid();

        return [
            'endpoint_id' => HrWebhookEndpoint::factory(),
            'event_id' => $id,
            'event' => 'test',
            'payload' => ['id' => $id, 'event' => 'test', 'created_at' => now()->toIso8601String(), 'data' => []],
            'status' => HrWebhookDelivery::PENDING,
            'attempts' => 0,
        ];
    }
}
