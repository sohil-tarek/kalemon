<?php

namespace App\Http\Requests\Platform\Media;

use App\Enums\MediaKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * multipart/form-data: `file` + `kind` (image, audio, transcript, xlsx). Allowed extensions and
 * maximum sizes per kind come from config/kalemon.php `media`. SVG is not accepted (it can carry scripts).
 */
class UploadMediaRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $kind = MediaKind::tryFrom((string) $this->input('kind'));
        $fileRules = ['required', 'file'];

        if ($kind !== null && $kind !== MediaKind::Video) {
            $fileRules[] = 'extensions:'.implode(',', config("kalemon.media.extensions.{$kind->value}"));
            $fileRules[] = 'max:'.config("kalemon.media.max_kb.{$kind->value}");
        }

        return [
            'kind' => ['required', Rule::enum(MediaKind::class)->except([MediaKind::Video])],
            'file' => $fileRules,
        ];
    }

    public function kind(): MediaKind
    {
        return $this->enum('kind', MediaKind::class);
    }
}
