<?php

namespace Database\Factories;

use App\Models\Club;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\ClubDocument> */
class ClubDocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'club_id' => Club::factory(),
            'type' => 'federation_registration',
            'file_path' => 'club-documents/'.fake()->uuid().'.pdf',
            'original_name' => 'federation-registration.pdf',
        ];
    }
}
