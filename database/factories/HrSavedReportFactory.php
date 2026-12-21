<?php

namespace Database\Factories;

use App\Models\HrSavedReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSavedReport> */
class HrSavedReportFactory extends Factory
{
    /** A private list of people with their company. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'People by company',
            'dataset' => 'people',
            'definition' => ['dataset' => 'people', 'columns' => ['name', 'company', 'country'], 'filters' => [], 'conditions' => []],
            'owner_id' => User::factory(),
            'shared' => false,
            'pinned' => false,
        ];
    }

    /** @param  array<string, mixed>  $definition */
    public function defined(array $definition): static
    {
        return $this->state(fn (): array => ['dataset' => $definition['dataset'], 'definition' => $definition]);
    }

    public function shared(): static
    {
        return $this->state(['shared' => true]);
    }

    public function ownedBy(User $owner): static
    {
        return $this->state(['owner_id' => $owner->id]);
    }

    public function weeklyOn(int $weekday, string $format = 'xlsx', string $since = '2000-01-01'): static
    {
        return $this->state(['schedule_frequency' => 'weekly', 'schedule_day' => $weekday, 'schedule_format' => $format, 'schedule_since' => $since]);
    }

    public function monthlyOn(int $day, string $format = 'xlsx', string $since = '2000-01-01'): static
    {
        return $this->state(['schedule_frequency' => 'monthly', 'schedule_day' => $day, 'schedule_format' => $format, 'schedule_since' => $since]);
    }
}
