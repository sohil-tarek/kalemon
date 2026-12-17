<?php

namespace App\Actions\ContentTypes;

use App\Enums\ActiveStatus;
use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\ContentType;
use App\Support\Audit;
use App\Support\ContentImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Adds and changes content types and their fields (rule 8). The six core types are fixed:
 * only the courses they are available in may change (rule 17).
 */
class ManageContentTypes
{
    /**
     * @param  array{name: string, symbol: string, fields?: list<array{field_key: string, name: string, data_kind: string, is_required?: bool}>, course_ids?: list<int>}  $data
     */
    public function create(array $data, ?UploadedFile $image = null): ContentType
    {
        return DB::transaction(function () use ($data, $image): ContentType {
            $type = ContentType::query()->create([
                'name' => $data['name'],
                'symbol' => $data['symbol'],
                'is_core' => false,
                'status' => ActiveStatus::Active,
                'created_by' => request()->user()?->getKey(),
                'image_path' => $image === null ? null : ContentImage::store($image),
            ]);

            $this->replaceFields($type, $data['fields'] ?? []);
            $type->courses()->sync($data['course_ids'] ?? []);

            Audit::record('content_type.created', AuditCategory::Content, $type, $type->name, [
                'fields' => array_column($data['fields'] ?? [], 'field_key'),
            ]);

            return $type;
        });
    }

    /**
     * @param  array{name?: string, symbol?: string, fields?: list<array<string, mixed>>, course_ids?: list<int>}  $changes
     */
    public function update(ContentType $type, array $changes, ?UploadedFile $image = null): ContentType
    {
        $definitionChanges = array_intersect_key($changes, array_flip(['name', 'symbol', 'fields']));

        if ($type->is_core && $definitionChanges !== []) {
            throw BusinessRuleException::make('CORE_CONTENT_TYPE_LOCKED');
        }

        return DB::transaction(function () use ($type, $changes, $image): ContentType {
            $previous = $type->image_path;
            $type->fill(array_intersect_key($changes, array_flip(['name', 'symbol'])));

            if ($image !== null) {
                $type->image_path = ContentImage::store($image);
            }

            $dirty = $type->getDirty();
            $type->save();
            ContentImage::forget($previous === $type->image_path ? null : $previous);

            if (array_key_exists('fields', $changes)) {
                $this->replaceFields($type, $changes['fields']);
            }

            $courseChanges = array_key_exists('course_ids', $changes) ? $type->courses()->sync($changes['course_ids']) : null;

            Audit::record('content_type.updated', AuditCategory::Content, $type, $type->name, array_filter([
                'changed' => $dirty ?: null,
                'fields' => array_key_exists('fields', $changes) ? array_column($changes['fields'], 'field_key') : null,
                'courses' => $courseChanges,
            ]));

            return $type;
        });
    }

    public function archive(ContentType $type): ContentType
    {
        return $this->setStatus($type, ActiveStatus::Archived, 'content_type.archived');
    }

    public function restore(ContentType $type): ContentType
    {
        return $this->setStatus($type, ActiveStatus::Active, 'content_type.restored');
    }

    /**
     * Deletes a custom type that no element uses. Otherwise archive it (CONTENT_TYPE_IN_USE).
     */
    public function delete(ContentType $type): void
    {
        if ($type->is_core) {
            throw BusinessRuleException::make('CORE_CONTENT_TYPE_LOCKED');
        }

        if ($type->elements()->exists()) {
            throw BusinessRuleException::make('CONTENT_TYPE_IN_USE');
        }

        DB::transaction(function () use ($type): void {
            $path = $type->image_path;
            Audit::record('content_type.deleted', AuditCategory::Content, null, $type->name, ['symbol' => $type->symbol]);
            $type->courses()->detach();
            $type->delete();
            ContentImage::forget(is_string($path) ? $path : null);
        });
    }

    /**
     * Replaces the field list. Field keys of existing elements' data are left as they are.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    private function replaceFields(ContentType $type, array $fields): void
    {
        $type->fields()->delete();

        foreach (array_values($fields) as $i => $field) {
            $type->fields()->create([
                'field_key' => $field['field_key'],
                'name' => $field['name'],
                'data_kind' => $field['data_kind'],
                'is_required' => (bool) ($field['is_required'] ?? false),
                'sort_order' => $i + 1,
            ]);
        }
    }

    private function setStatus(ContentType $type, ActiveStatus $status, string $action): ContentType
    {
        return DB::transaction(function () use ($type, $status, $action): ContentType {
            $type->update(['status' => $status]);
            Audit::record($action, AuditCategory::Content, $type, $type->name);

            return $type;
        });
    }
}
