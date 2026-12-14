<?php

namespace App\Http\Requests\Portal\School;

use App\Exceptions\BusinessRuleException;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolSettingsCatalog;
use App\Services\Portal\SchoolSettingsView;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Partial save of the school identity form. Email is rejected before the other rules.
 */
class UpdateSchoolSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('email')) {
            $current = mb_strtolower((string) app(SchoolSettingsView::class)->email(app(SchoolContext::class)->school()));
            $sent = mb_strtolower(trim((string) $this->input('email')));

            if ($sent !== $current) {
                throw BusinessRuleException::make('EMAIL_NOT_EDITABLE', 409, ['field' => 'email']);
            }

            $this->replace($this->except('email'));
        }

        $trimmed = [];
        foreach (['nameAr', 'nameEn'] as $key) {
            if ($this->exists($key) && is_string($this->input($key))) {
                $trimmed[$key] = trim($this->input($key));
            }
        }

        if ($trimmed !== []) {
            $this->merge($trimmed);
        }

        if ($this->exists('nameEn') && $this->input('nameEn') === '') {
            $this->merge(['nameEn' => null]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'nameAr' => ['sometimes', 'required', 'string', 'min:2', 'max:120', 'regex:/\p{Arabic}/u'],
            'nameEn' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[\p{Latin}\p{N}\p{P}\p{Zs}]*$/u'],
            'timezone' => ['sometimes', 'required', 'string', Rule::in(SchoolSettingsCatalog::timezoneIds()), 'timezone:all'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nameAr.required' => __('school_settings.name_ar_required'),
            'nameAr.min' => __('school_settings.name_ar_length'),
            'nameAr.max' => __('school_settings.name_ar_length'),
            'nameAr.regex' => __('school_settings.name_ar_arabic'),
            'nameEn.max' => __('school_settings.name_en_length'),
            'nameEn.regex' => __('school_settings.name_en_latin'),
            'timezone.required' => __('school_settings.timezone_invalid'),
            'timezone.in' => __('school_settings.timezone_invalid'),
            'timezone.timezone' => __('school_settings.timezone_invalid'),
        ];
    }

    /**
     * @return array{nameAr?: string, nameEn?: ?string, timezone?: string}
     */
    public function identity(): array
    {
        return $this->safe()->only(['nameAr', 'nameEn', 'timezone']);
    }
}
