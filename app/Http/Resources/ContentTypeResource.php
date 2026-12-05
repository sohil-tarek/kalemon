<?php

namespace App\Http\Resources;

use App\Models\ContentType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin ContentType
 */
class ContentTypeResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'symbol' => $this->symbol,
            'is_core' => $this->is_core,
            'status' => $this->status->value,
            'fields' => fn (): array => $this->fields->map(fn ($field): array => [
                'key' => $field->field_key,
                'name' => $field->name,
                'data_kind' => $field->data_kind->value,
                'is_required' => $field->is_required,
            ])->all(),
        ];
    }
}
