<?php

namespace App\Http\Requests\Platform\Content;

class DivisionRequest extends ContentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'code' => [...$this->presence(), 'string', 'max:20', $this->uniqueInVersion('divisions', 'code', $this->route('division'))],
            'name' => [...$this->presence(), 'string', 'max:150'],
            ...$this->imageRule(),
        ];
    }
}
