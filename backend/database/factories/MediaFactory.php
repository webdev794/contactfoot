<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\Media> */
class MediaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'video',
            'video_uid' => fake()->regexify('[a-f0-9]{32}'),
            'category' => 'highlights',
            'title' => 'Highlights '.now()->year,
            'visibility' => 'public',
            'duration_seconds' => fake()->numberBetween(60, 300),
        ];
    }

    public function photo(): static
    {
        return $this->state([
            'kind' => 'photo',
            'video_uid' => null,
            'file_path' => 'media/'.fake()->uuid().'.jpg',
            'category' => 'portrait',
            'title' => null,
            'duration_seconds' => null,
        ]);
    }

    public function verifiedClubsOnly(): static
    {
        return $this->state(['visibility' => 'verified_clubs']);
    }
}
