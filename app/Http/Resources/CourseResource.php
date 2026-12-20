<?php

namespace App\Http\Resources;

use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Course
 */
class CourseResource extends JsonApiResource
{
    /**
     * Includable with ?include=brand,axes,versions,publishedVersion,draftVersion
     *
     * @var array<string, class-string>
     */
    public $relationships = [
        'brand' => BrandResource::class,
        'axes' => AxisResource::class,
        'versions' => CourseVersionResource::class,
        'publishedVersion' => CourseVersionResource::class,
        'draftVersion' => CourseVersionResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'brand_id' => $this->brand_id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category->value,
            'category_label' => $this->category->label(),
            'content_language' => $this->content_language,
            'division_type' => $this->division_type->value,
            'division_type_label' => $this->division_type->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'visible_to_all_schools' => $this->visible_to_all_schools,
            'is_pinned' => $this->is_pinned,
            'is_published' => $this->published_version_id !== null && ! $this->resource->isOffline(),
            'published_version_id' => $this->published_version_id,
            'draft_version_id' => $this->draft_version_id,
            'institutions_count' => fn (): int => $this->enabled_institutions_count
                ?? $this->institutions()->wherePivot('is_enabled', true)->count(),
            'content_type_ids' => fn (): array => ($this->resource->relationLoaded('contentTypes')
                ? $this->contentTypes->pluck('id')
                : $this->contentTypes()->pluck('content_types.id'))->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * `meta.enablement` when listed for an institution; `meta.can` for the platform team.
     *
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $meta = [];
        $pivot = $this->resource->getRelationValue('pivot');

        if ($pivot !== null && isset($pivot->is_enabled)) {
            $meta['enablement'] = [
                'is_enabled' => (bool) $pivot->is_enabled,
                'enabled_at' => $pivot->enabled_at?->toIso8601ZuluString(),
                'disabled_at' => $pivot->disabled_at?->toIso8601ZuluString(),
            ];
        }

        $viewer = $request->user();

        if ($viewer !== null && $viewer->isPlatformUser()) {
            $meta['can'] = [
                'update' => $viewer->can('update', $this->resource),
                'change_visibility' => $viewer->can('changeVisibility', $this->resource),
                'manage_axes' => $viewer->can('manageAxes', $this->resource),
                'manage_versions' => $viewer->can('manageVersions', $this->resource),
                'publish' => $viewer->can('publish', $this->resource),
                'archive' => ! $this->resource->isArchived() && $viewer->can('archive', $this->resource),
                'restore' => $this->resource->isArchived() && $viewer->can('archive', $this->resource),
                'delete' => $viewer->can('delete', $this->resource),
            ];
        }

        return $meta;
    }
}
