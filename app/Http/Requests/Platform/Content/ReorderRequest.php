<?php

namespace App\Http\Requests\Platform\Content;

use Illuminate\Foundation\Http\FormRequest;

class ReorderRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'uids' => ['required', 'array', 'min:1', 'max:500'],
            'uids.*' => ['string', 'size:26', 'distinct'],
        ];
    }
}
