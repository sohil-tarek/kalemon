<?php

namespace App\Http\Requests\Platform\Content;

use Illuminate\Validation\Rule;

class VocabularyItemRequest extends ContentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'division_uid' => $this->isCreate() ? ['required', 'string', $this->inVersion('divisions')] : ['prohibited'],
            'word' => [...$this->presence(), 'string', 'max:100'],
            'word_vocalized' => ['sometimes', 'nullable', 'string', 'max:150'],
            'image_media_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')],
            'audio_media_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media_assets', 'id')],
            'has_human_audio' => ['sometimes', 'boolean'],
        ];
    }
}
