<?php

namespace App\Http\Requests\Platform\Badges;

use App\Support\BadgeImage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * multipart/form-data `file`: a square PNG or SVG, at least 512×512, up to 2 MB.
 */
class BadgeImageRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'file' => [
                'required', 'file', 'max:'.BadgeImage::MAX_KB, 'mimes:png,svg',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || ! $value->isValid()) {
                        return;
                    }

                    $error = BadgeImage::problem($value);

                    if ($error !== null) {
                        $fail(__('badges.image.'.$error, ['min' => BadgeImage::MIN_SIZE]));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.mimes' => __('badges.image.format'),
            'file.max' => __('badges.image.too_big'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['file' => __('badges.attributes.image_url')];
    }
}
