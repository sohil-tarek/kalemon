<?php

namespace Database\Factories;

use App\Enums\ExternalProvider;
use App\Enums\MediaKind;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MediaAsset>
 */
class MediaAssetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => MediaKind::Image,
            'disk' => 'public',
            'path' => 'media/'.fake()->uuid().'.png',
            'mime_type' => 'image/png',
            'size_bytes' => fake()->numberBetween(1_000, 500_000),
            'original_name' => fake()->word().'.png',
            'uploaded_by' => User::factory(),
        ];
    }

    public function youtube(): static
    {
        return $this->state(fn (): array => [
            'kind' => MediaKind::Video,
            'disk' => null,
            'path' => null,
            'mime_type' => null,
            'size_bytes' => null,
            'original_name' => null,
            'external_provider' => ExternalProvider::Youtube,
            'external_url' => 'https://www.youtube.com/watch?v='.fake()->bothify('???########'),
        ]);
    }
}
