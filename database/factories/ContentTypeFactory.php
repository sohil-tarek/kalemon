<?php

namespace Database\Factories;

use App\Enums\ActiveStatus;
use App\Models\ContentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContentType>
 */
class ContentTypeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word(),
            'symbol' => fake()->unique()->lexify('??'),
            'is_core' => false,
            'status' => ActiveStatus::Active,
        ];
    }

    public function core(): static
    {
        return $this->state(fn (): array => ['is_core' => true]);
    }
}
