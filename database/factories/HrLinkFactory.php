<?php

namespace Database\Factories;

use App\Models\HrLink;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrLink> */
class HrLinkFactory extends Factory
{
    /** A connected link on which this install is the head office of a sample subsidiary. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'link_key' => Str::lower(Str::random(40)),
            'side' => HrLink::HEAD_OFFICE,
            'remote_name' => 'SAMPLE Subsidiary '.fake()->unique()->numberBetween(1, 99999),
            'remote_url' => 'https://subsidiary.example.com',
            'remote_install_id' => Str::lower(Str::random(32)),
            'secret' => Str::random(64),
            'status' => HrLink::CONNECTED,
        ];
    }

    /** This install is the subsidiary; the other install is its head office. */
    public function subsidiary(): static
    {
        return $this->state(['side' => HrLink::SUBSIDIARY, 'remote_name' => 'SAMPLE Head office', 'remote_url' => 'https://head-office.example.com']);
    }

    /** @param  list<string>  $switches  Columns of HrLink::SWITCHES to turn on. */
    public function sharing(array $switches = ['share_org', 'share_directory', 'share_leave']): static
    {
        return $this->state(array_fill_keys($switches, true));
    }
}
