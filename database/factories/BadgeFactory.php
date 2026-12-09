<?php

namespace Database\Factories;

use App\Enums\BadgeStatus;
use App\Enums\BadgeType;
use App\Models\Badge;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Badge>
 */
class BadgeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name_ar' => 'شارة '.fake()->unique()->numberBetween(1, 99999),
            'name_en' => null,
            'message_ar' => 'أحسنت! واصل التقدّم.',
            'message_en' => null,
            'image_url' => 'https://example.com/badges/star.png',
            'type' => BadgeType::Effort,
            'visibility' => ['bareq'],
            'status' => BadgeStatus::Draft,
        ];
    }

    public function active(): static
    {
        return $this->state(['status' => BadgeStatus::Active]);
    }
}
