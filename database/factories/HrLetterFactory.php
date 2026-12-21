<?php

namespace Database\Factories;

use App\Hr\LetterType;
use App\Models\HrLetter;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrLetter> */
class HrLetterFactory extends Factory
{
    /** An employment letter someone has asked for. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => LetterType::Employment,
            'addressed_to' => 'SAMPLE Bank',
            'purpose' => 'SAMPLE purpose',
            'status' => HrLetter::REQUESTED,
        ];
    }
}
