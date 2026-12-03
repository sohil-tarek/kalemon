<?php

namespace Database\Factories;

use App\Enums\SchoolRequestStatus;
use App\Enums\SchoolRequestType;
use App\Models\Institution;
use App\Models\SchoolRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolRequest>
 */
class SchoolRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'institution_id' => Institution::factory(),
            'submitted_by' => User::factory()->school(),
            'type' => SchoolRequestType::Support,
            'title' => fake()->sentence(4),
            'details' => fake()->paragraph(),
            'status' => SchoolRequestStatus::Open,
        ];
    }
}
