<?php

namespace App\Rules;

use App\Enums\MediaKind;
use App\Models\MediaAsset;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A file inside an element's `data`: the id of an uploaded media asset of the right kind
 * (POST /platform/media), or a URL / stored path string (≤ 500 characters).
 */
class MediaReference implements ValidationRule
{
    public function __construct(private MediaKind $kind, private string $message) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            if (! MediaAsset::query()->whereKey((int) $value)->where('kind', $this->kind)->exists()) {
                $fail($this->message);
            }

            return;
        }

        if (! is_string($value) || $value === '' || mb_strlen($value) > 500) {
            $fail($this->message);
        }
    }
}
