<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\CoachProfile> */
class CoachProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(['role' => 'coach']),
            'name' => fake()->name(),
            'declared_licence' => fake()->randomElement(['CAF A', 'CAF B', 'CAF C', 'UEFA B']),
            'speciality' => fake()->randomElement(['head_coach', 'assistant_coach', 'goalkeeping_coach', 'fitness_coach', 'youth_coach']),
            'languages' => ['fr', 'en'],
            'availability' => 'Immediately',
            'date_of_birth' => fake()->dateTimeBetween('-60 years', '-28 years')->format('Y-m-d'),
            'origin_country' => fake()->randomElement(['CI', 'SN', 'CM', 'GH', 'NG']),
            'plan' => 'free',
        ];
    }
}
