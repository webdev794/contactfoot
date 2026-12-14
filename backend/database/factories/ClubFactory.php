<?php

namespace Database\Factories;

use App\Models\Club;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Club> */
class ClubFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->city().' FC',
            'country' => fake()->randomElement(['BE', 'FR', 'PT', 'MA', 'SN', 'NO']),
            'city' => fake()->city(),
            'federation' => 'National federation',
            'level' => fake()->randomElement(['first_tier', 'second_tier', 'third_tier']),
            'crest_primary' => fake()->hexColor(),
            'crest_secondary' => '#ffffff',
        ];
    }

    public function verified(): static
    {
        return $this->afterMaking(fn (Club $club) => $club->forceFill(['verification_status' => 'verified', 'verified_at' => now()]));
    }

    public function rejected(): static
    {
        return $this->afterMaking(fn (Club $club) => $club->forceFill(['verification_status' => 'rejected']));
    }
}
