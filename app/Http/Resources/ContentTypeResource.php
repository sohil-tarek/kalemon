<?php

namespace App\Http\Resources;

use App\Models\ContentType;
use App\Support\ContentImage;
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
            'image_url' => ContentImage::url($this->image_path),
            'is_core' => $this->is_core,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'fields' => fn (): array => $this->resource->loadMissing('fields')->fields->map(fn ($field): array => [
                'key' => $field->field_key,
                'name' => $field->name,
                'data_kind' => $field->data_kind->value,
                'data_kind_label' => $field->data_kind->label(),
                'is_required' => $field->is_required,
                'sort_order' => $field->sort_order,
            ])->all(),
            'course_ids' => fn (): array => $this->resource->loadMissing('courses:id')->courses->pluck('id')->all(),
            'elements_count' => fn (): int => $this->elements_count ?? $this->elements()->count(),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $viewer = $request->user();

        if ($viewer === null || ! $viewer->isPlatformUser()) {
            return [];
        }

        return ['can' => [
            'update' => $viewer->can('update', $this->resource),
            'edit_definition' => $viewer->can('update', $this->resource) && ! $this->is_core,
            'archive' => $viewer->can('archive', $this->resource),
            'restore' => $viewer->can('restore', $this->resource),
            'delete' => $viewer->can('delete', $this->resource),
        ]];
    }
}
