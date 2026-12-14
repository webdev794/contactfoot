<?php

namespace Database\Factories;

use App\Models\Club;
use App\Models\Offer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Offer> */
class OfferFactory extends Factory
{
    public function definition(): array
    {
        return [
            'club_id' => Club::factory()->verified(),
            'role' => 'player',
            'position' => fake()->randomElement(['centre_back', 'central_midfielder', 'winger', 'striker']),
            'type' => fake()->randomElement(['trial', 'pro_contract']),
            'country' => 'BE',
            'level' => 'second_tier',
            'age_min' => 18,
            'age_max' => 25,
            'deadline' => now()->addDays(30)->format('Y-m-d'),
            'free_trial_declared' => true,
            'description' => fake()->sentence(12),
        ];
    }

    /** Published (goes through the publishing rules on save). */
    public function published(): static
    {
        return $this->afterMaking(fn (Offer $offer) => $offer->forceFill(['status' => 'published']));
    }

    public function forCoaches(string $position = 'assistant_coach'): static
    {
        return $this->state(['role' => 'coach', 'position' => $position, 'type' => 'coaching_job', 'age_min' => null, 'age_max' => null]);
    }
}
