<?php

namespace Database\Factories;

use App\Models\Offer;
use App\Models\PlayerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\Application> (the apply rules run on create, so the default user is an adult player) */
class ApplicationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => fn () => PlayerProfile::factory()->aged(22)->create()->user_id,
            'offer_id' => Offer::factory()->published(),
            'message' => fake()->sentence(15),
        ];
    }
}
