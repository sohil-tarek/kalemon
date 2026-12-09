<?php

namespace App\Http\Resources;

use App\Enums\BadgeVisibility;
use App\Models\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Badge
 */
class BadgeResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'message_ar' => $this->message_ar,
            'message_en' => $this->message_en,
            'image_url' => $this->image_url,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'visibility' => $this->visibility ?? [],
            'visibility_labels' => array_map(fn (string $value): string => BadgeVisibility::tryFrom($value)?->label() ?? $value, $this->visibility ?? []),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'awarded_count' => $this->awardedCount(),
            'missing_for_activation' => $this->resource->missingForActivation(),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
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

        $canChangeStatus = $viewer->can('changeStatus', $this->resource);

        return ['can' => [
            'update' => $viewer->can('update', $this->resource),
            'activate' => $canChangeStatus && $this->status->value !== 'active' && $this->resource->missingForActivation() === [],
            'disable' => $canChangeStatus && $this->status->value === 'active',
            'delete' => $viewer->can('delete', $this->resource) && $this->awardedCount() === 0,
        ]];
    }

    private function awardedCount(): int
    {
        return (int) ($this->resource->getAttribute('awarded_count') ?? $this->resource->awards()->count());
    }
}
