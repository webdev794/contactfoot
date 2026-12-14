<?php

namespace Database\Factories;

use App\Models\Application;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\ApplicationStatusHistory> */
class ApplicationStatusHistoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'from_status' => 'sent',
            'to_status' => 'seen',
        ];
    }
}
