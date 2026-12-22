<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\TeacherUpload;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UploadController extends Controller
{
    use TeacherJson;

    /** @var array<string, array{mimes: list<string>, max_kb: int}> */
    private const PURPOSES = [
        'badge_image' => ['mimes' => ['png', 'svg'], 'max_kb' => 512],
        'library_file' => ['mimes' => ['pdf', 'mp4', 'mp3', 'png', 'jpg', 'jpeg'], 'max_kb' => 51200],
        'grading_item_prompt' => ['mimes' => ['mp3', 'm4a', 'wav', 'png', 'jpg', 'jpeg', 'pdf'], 'max_kb' => 20480],
        'grading_voice_comment' => ['mimes' => ['mp3', 'm4a', 'wav', 'webm', 'ogg'], 'max_kb' => 10240],
        'message_attachment' => ['mimes' => ['pdf', 'png', 'jpg', 'jpeg'], 'max_kb' => 10240],
        'post_attachment' => ['mimes' => ['pdf', 'png', 'jpg', 'jpeg'], 'max_kb' => 10240],
    ];

    public function __construct(private TeacherScope $scope) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', Rule::in(array_keys(self::PURPOSES))],
            'file' => ['required', 'file'],
        ]);
        $file = $request->file('file');
        $rules = self::PURPOSES[$data['purpose']];
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');
        if (! in_array($extension, $rules['mimes'], true) || $file->getSize() > $rules['max_kb'] * 1024) {
            throw BusinessRuleException::make($file->getSize() > $rules['max_kb'] * 1024 ? 'UPLOAD_TOO_LARGE' : 'UPLOAD_TYPE_UNSUPPORTED', 422);
        }

        $path = 'teacher-uploads/'.$this->scope->schoolId().'/'.Str::uuid().'.'.$extension;
        Storage::disk(config('kalemon.media.disk'))->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'public']);

        $upload = TeacherUpload::query()->create([
            'institution_id' => $this->scope->schoolId(),
            'member_id' => $this->scope->memberId(),
            'purpose' => $data['purpose'],
            'path' => $path,
            'mime' => $this->mime($file, $extension),
            'size' => $file->getSize(),
        ]);

        return $this->json('teacher-uploads', $upload->id, [
            'url' => Storage::disk(config('kalemon.media.disk'))->url($path),
            'mime' => $upload->mime,
            'size' => $upload->size,
            'duration_sec' => $upload->duration_sec,
            'purpose' => $upload->purpose,
        ], [], 201);
    }

    private function mime(UploadedFile $file, string $extension): string
    {
        return match ($extension) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            default => $file->getMimeType() ?: 'application/octet-stream',
        };
    }
}
