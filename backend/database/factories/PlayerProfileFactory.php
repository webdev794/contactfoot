<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\PlayerProfile> */
class PlayerProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(['role' => 'player']),
            'name' => fake()->name(),
            'position' => fake()->randomElement(['goalkeeper', 'centre_back', 'right_back', 'central_midfielder', 'attacking_midfielder', 'winger', 'striker']),
            'strong_foot' => fake()->randomElement(['left', 'right', 'both']),
            'date_of_birth' => fake()->dateTimeBetween('-30 years', '-18 years')->format('Y-m-d'),
            'height_cm' => fake()->numberBetween(165, 195),
            'origin_country' => fake()->randomElement(['CI', 'SN', 'CM', 'GH', 'NG', 'ML', 'MA']),
            'residence_country' => fake()->randomElement(['CI', 'SN', 'CM', 'GH', 'NG', 'ML', 'MA']),
            'bio' => null,
            'current_club' => null,
            'plan' => 'free',
        ];
    }

    /** Born $years years ago (minus a day so the age is exact). */
    public function aged(int $years): static
    {
        return $this->state(['date_of_birth' => now()->subYears($years)->subDay()->format('Y-m-d')]);
    }

    public function minor(int $years = 16): static
    {
        return $this->aged($years);
    }
}
