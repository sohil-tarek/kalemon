<?php

namespace Database\Factories;

use App\Models\Learner;
use App\Models\LearnerUpload;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearnerUpload>
 */
class LearnerUploadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'institution_id' => null,
            'purpose' => 'recording',
            'path' => 'learner-uploads/sample.webm',
            'mime' => 'audio/webm',
            'size' => 1024,
        ];
    }
}
