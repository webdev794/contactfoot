<?php

namespace Database\Factories;

use App\Models\Offer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\Report> */
class ReportFactory extends Factory
{
    public function definition(): array
    {
        return [
            'reporter_id' => User::factory(),
            'is_anonymous' => false,
            'type' => 'other',
            'reportable_type' => Offer::class,
            'reportable_id' => Offer::factory()->published(),
            'description' => fake()->sentence(),
        ];
    }

    public function anonymous(): static
    {
        return $this->state(['is_anonymous' => true]);
    }
}
