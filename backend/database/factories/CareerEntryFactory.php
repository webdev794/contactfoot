<?php

namespace Database\Factories;

use App\Models\PlayerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\CareerEntry> */
class CareerEntryFactory extends Factory
{
    public function definition(): array
    {
        $year = fake()->numberBetween(2018, 2025);

        return [
            'player_profile_id' => PlayerProfile::factory(),
            'year' => $year,
            'season' => $year.'/'.substr((string) ($year + 1), 2),
            'type' => 'season',
            'club_name' => fake()->company().' FC',
            'matches' => fake()->numberBetween(5, 34),
            'goals' => fake()->numberBetween(0, 15),
            'assists' => fake()->numberBetween(0, 10),
        ];
    }

    public function verified(string $level = 'club_confirmed'): static
    {
        return $this->afterCreating(fn ($entry) => $entry->setVerificationLevel($level));
    }
}
