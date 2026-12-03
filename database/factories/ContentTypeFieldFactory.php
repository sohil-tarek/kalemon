<?php

namespace Database\Factories;

use App\Enums\FieldDataKind;
use App\Models\ContentType;
use App\Models\ContentTypeField;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContentTypeField>
 */
class ContentTypeFieldFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'content_type_id' => ContentType::factory(),
            'field_key' => fake()->unique()->slug(2),
            'name' => fake()->word(),
            'data_kind' => FieldDataKind::Text,
            'is_required' => false,
            'sort_order' => 0,
        ];
    }
}
