<?php

namespace App\Http\Resources;

use App\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A bank question with its options inline.
 *
 * @mixin Question
 */
class QuestionResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'course_id' => $this->course_id,
            'lesson_outcome_uid' => $this->lesson_outcome_uid,
            'unit_outcome_uid' => $this->unit_outcome_uid,
            'axis_id' => $this->axis_id,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'mark' => $this->mark,
            'prompt' => $this->prompt,
            'prompt_audio_media_id' => $this->prompt_audio_media_id,
            'prompt_image_media_id' => $this->prompt_image_media_id,
            'explanation' => $this->explanation,
            'explanation_image_media_id' => $this->explanation_image_media_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'options' => fn (): array => $this->resource->loadMissing('options')->options->map(fn ($option): array => [
                'id' => $option->id,
                'text' => $option->text,
                'media_id' => $option->media_id,
                'is_correct' => $option->is_correct,
                'correct_position' => $option->correct_position,
                'match_key' => $option->match_key,
                'side' => $option->side?->value,
                'sort_order' => $option->sort_order,
            ])->all(),
            'used_in_exams' => fn (): int => $this->exams_count ?? $this->exams()->count(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
