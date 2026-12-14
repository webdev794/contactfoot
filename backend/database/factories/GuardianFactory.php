<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\Guardian> */
class GuardianFactory extends Factory
{
    public function definition(): array
    {
        return [
            'guardian_user_id' => User::factory()->state(['role' => 'player']),
            'minor_user_id' => User::factory()->state(['role' => 'player']),
            'relationship' => 'parent',
            'consent_at' => now(),
        ];
    }

    public function pending(): static
    {
        return $this->state(['consent_at' => null]);
    }
}
