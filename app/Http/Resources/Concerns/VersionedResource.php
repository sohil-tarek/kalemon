<?php

namespace App\Http\Resources\Concerns;

use Illuminate\Http\Request;

/**
 * Versioned content is identified by its stable `uid` (the same in every course version).
 */
trait VersionedResource
{
    public function toId(Request $request): string
    {
        return $this->uid;
    }

    /**
     * Fields every versioned resource shares.
     *
     * @return array<string, mixed>
     */
    protected function versionAttributes(): array
    {
        $attributes = [
            'course_version_id' => $this->course_version_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
        ];

        if (array_key_exists('change_state', $this->resource->getAttributes())) {
            $attributes['change_state'] = $this->change_state->value;
            $attributes['change_state_label'] = $this->change_state->label();
        }

        return $attributes;
    }
}
