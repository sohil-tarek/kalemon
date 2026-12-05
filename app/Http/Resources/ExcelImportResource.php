<?php

namespace App\Http\Resources;

use App\Models\ExcelImport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * An Excel import with its check report (errors and warnings by sheet / row / column, and a summary).
 *
 * @mixin ExcelImport
 */
class ExcelImportResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $report = $this->validation_report;
        unset($report['plan']);

        return [
            'goal' => $this->goal->value,
            'goal_label' => $this->goal->label(),
            'course_id' => $this->course_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'file' => fn (): ?array => ($file = $this->resource->loadMissing('file')->file) === null ? null : [
                'id' => $file->id,
                'original_name' => $file->original_name,
                'size_bytes' => $file->size_bytes,
            ],
            'report' => $report,
            'resulting_version_id' => $this->resulting_version_id,
            'uploaded_by' => $this->uploaded_by,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
