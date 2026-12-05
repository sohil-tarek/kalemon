<?php

namespace App\Services\Content;

use App\Enums\FieldDataKind;
use App\Models\ContentType;
use Illuminate\Validation\Rule;

/**
 * Validation rules for `lesson_elements.data`, built from the content type's fields
 * (business rule 8). Required fields are NOT enforced while drafting — the publish
 * checks do that — but unknown keys and wrong value types are refused.
 */
class ElementDataRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function for(ContentType $type): array
    {
        $fields = $type->fields;
        $rules = ['data' => ['nullable', 'array:'.$fields->pluck('field_key')->implode(',')]];

        foreach ($fields as $field) {
            $rules['data.'.$field->field_key] = match ($field->data_kind) {
                FieldDataKind::Url => ['nullable', 'url', 'max:500'],
                FieldDataKind::Text => ['nullable', 'string', 'max:5000'],
                FieldDataKind::RichText => ['nullable', 'string', 'max:50000'],
                FieldDataKind::Number => ['nullable', 'numeric'],
                FieldDataKind::Duration => ['nullable', 'integer', 'min:0', 'max:86400'],
                FieldDataKind::LanguageList => ['nullable', 'array'],
                FieldDataKind::BankItems, FieldDataKind::ImageText => ['nullable', 'array'],
                FieldDataKind::Image, FieldDataKind::AudioFile, FieldDataKind::TranscriptFile => ['nullable', Rule::anyOf([['integer'], ['string', 'max:500']])],
            };

            if ($field->data_kind === FieldDataKind::LanguageList) {
                $rules['data.'.$field->field_key.'.*'] = ['string', 'max:10'];
            }
        }

        return $rules;
    }
}
