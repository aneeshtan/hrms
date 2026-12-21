<?php

namespace Database\Factories;

use App\Models\HrLink;
use App\Models\HrLinkTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrLinkTransfer> */
class HrLinkTransferFactory extends Factory
{
    /** An incoming transfer waiting for a decision. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'transfer_id' => (string) Str::uuid(),
            'direction' => HrLinkTransfer::INCOMING,
            'link_id' => HrLink::factory(),
            'destination_name' => 'SAMPLE Head office',
            'origin_name' => 'SAMPLE Subsidiary',
            'person_name' => fake()->name(),
            'effective_on' => now()->addMonth()->toDateString(),
            'status' => HrLinkTransfer::WAITING,
            'pay_included' => false,
            'payload' => ['person' => ['name' => 'SAMPLE Person', 'work_email' => 'sample.person@example.com']],
        ];
    }
}
