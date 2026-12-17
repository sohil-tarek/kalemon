<?php

namespace App\Services\Content;

use App\Enums\FieldDataKind;
use App\Enums\MediaKind;
use App\Models\ContentType;
use App\Rules\MediaReference;
use Illuminate\Validation\Rule;

/**
 * Validation for `lesson_elements.data`, built from the content type's fields (business rule 8).
 *
 * `data` is an OBJECT whose keys are the type's `field_key`s (GET /platform/content-types/{id}
 * lists them). Required fields are NOT enforced while drafting — the publish checks do that —
 * but unknown keys and wrong value shapes are refused, each with a message that names the key
 * and the expected shape (and the allowed keys for an unknown one).
 */
class ElementDataRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function for(ContentType $type, ?int $courseId = null): array
    {
        $rules = ['data' => ['nullable', 'array']];

        foreach ($type->fields as $field) {
            $key = 'data.'.$field->field_key;
            $shape = self::shape($field->data_kind, $field->field_key);

            $rules[$key] = match ($field->data_kind) {
                FieldDataKind::Url => ['nullable', 'url', 'max:500'],
                FieldDataKind::Text => ['nullable', 'string', 'max:5000'],
                FieldDataKind::RichText => ['nullable', 'string', 'max:50000'],
                FieldDataKind::Number => ['nullable', 'numeric'],
                FieldDataKind::Exam => ['nullable', 'integer', Rule::exists('exams', 'id')->where('course_id', $courseId)],
                FieldDataKind::Duration => ['nullable', 'integer', 'min:0', 'max:86400'],
                FieldDataKind::LanguageList => ['nullable', 'array', 'max:20'],
                FieldDataKind::BankItems => ['nullable', 'array', 'max:200'],
                FieldDataKind::ImageText => ['nullable', 'array', 'max:100'],
                FieldDataKind::Image => ['nullable', new MediaReference(MediaKind::Image, $shape)],
                FieldDataKind::VideoFile => ['nullable', new MediaReference(MediaKind::Video, $shape)],
                FieldDataKind::AudioFile => ['nullable', new MediaReference(MediaKind::Audio, $shape)],
                FieldDataKind::ArchiveFile => ['nullable', new MediaReference(MediaKind::Archive, $shape)],
                FieldDataKind::TranscriptFile => ['nullable', new MediaReference(MediaKind::Transcript, $shape)],
            };

            match ($field->data_kind) {
                FieldDataKind::LanguageList => $rules[$key.'.*'] = ['string', 'max:10'],
                // Question ids from this course's question bank, in display order.
                FieldDataKind::BankItems => $rules[$key.'.*'] = ['integer', 'distinct', Rule::exists('questions', 'id')->where('course_id', $courseId)],
                // Cards / pages: {"image": media id|URL, "text": "…", "audio": media id|URL} — image or text required.
                FieldDataKind::ImageText => [
                    $rules[$key.'.*'] = ['array:image,text,audio'],
                    $rules[$key.'.*.text'] = ['nullable', 'string', 'max:5000', "required_without:{$key}.*.image"],
                    $rules[$key.'.*.image'] = ['nullable', new MediaReference(MediaKind::Image, $shape)],
                    $rules[$key.'.*.audio'] = ['nullable', new MediaReference(MediaKind::Audio, $shape)],
                ],
                default => null,
            };
        }

        return $rules;
    }

    private static function shape(FieldDataKind $kind, string $key): string
    {
        return __('elements.shape.'.$kind->value, ['key' => $key]);
    }

    /**
     * One message per field that says what shape the value must have.
     *
     * @return array<string, string>
     */
    public static function messages(ContentType $type): array
    {
        $messages = [];

        foreach ($type->fields as $field) {
            $key = $field->field_key;
            $shape = self::shape($field->data_kind, $key);

            foreach (['url', 'string', 'numeric', 'integer', 'array', 'min', 'max'] as $rule) {
                $messages["data.{$key}.{$rule}"] = $shape;
            }

            foreach (['string', 'max', 'integer', 'distinct', 'exists', 'array', 'required_without'] as $rule) {
                $messages["data.{$key}.*.{$rule}"] = $shape;
                $messages["data.{$key}.*.text.{$rule}"] = $shape;
            }
        }

        $messages['data.array'] = __('elements.data_not_object', ['keys' => self::keyList($type)]);

        return $messages;
    }

    /**
     * Problems the rules cannot express: `data` sent as a JSON list, and keys the type does not have.
     * Each unknown key gets its own error on `data.<key>` (pointer /data/<key>).
     *
     * @return array<string, string> field => message
     */
    public static function structureErrors(ContentType $type, mixed $data): array
    {
        if (! is_array($data) || $data === []) {
            return [];
        }

        if (array_is_list($data)) {
            return ['data' => __('elements.data_not_object', ['keys' => self::keyList($type)])];
        }

        $allowed = $type->fields->pluck('field_key')->all();
        $errors = [];

        foreach (array_keys($data) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $errors["data.{$key}"] = __('elements.unknown_key', [
                    'key' => $key,
                    'type' => $type->name,
                    'keys' => self::keyList($type),
                ]);
            }
        }

        return $errors;
    }

    /**
     * Media asset ids an element's data points to (file fields and the images/audio of cards).
     *
     * @param  array<string, mixed>|null  $data
     * @return list<int>
     */
    public static function mediaIds(ContentType $type, ?array $data): array
    {
        $ids = [];

        foreach ($type->fields as $field) {
            $value = $data[$field->field_key] ?? null;

            $candidates = match ($field->data_kind) {
                FieldDataKind::Image, FieldDataKind::VideoFile, FieldDataKind::AudioFile, FieldDataKind::ArchiveFile, FieldDataKind::TranscriptFile => [$value],
                FieldDataKind::ImageText => collect(is_array($value) ? $value : [])
                    ->flatMap(fn (mixed $card): array => is_array($card) ? [$card['image'] ?? null, $card['audio'] ?? null] : [])->all(),
                default => [],
            };

            foreach ($candidates as $candidate) {
                if (is_int($candidate) || (is_string($candidate) && ctype_digit($candidate))) {
                    $ids[] = (int) $candidate;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Question ids an element's data picks (bank_items fields).
     *
     * @param  array<string, mixed>|null  $data
     * @return list<int>
     */
    public static function questionIds(ContentType $type, ?array $data): array
    {
        return $type->fields->where('data_kind', FieldDataKind::BankItems)
            ->flatMap(fn ($field): array => is_array($data[$field->field_key] ?? null) ? $data[$field->field_key] : [])
            ->filter(fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()->values()->all();
    }

    private static function keyList(ContentType $type): string
    {
        $keys = $type->fields->pluck('field_key')->all();

        return $keys === [] ? '—' : implode(', ', $keys);
    }
}
