<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class EnumController extends Controller
{
    /**
     * Every enum the API uses, with translated labels, so the client never hard-codes them.
     */
    public function __invoke(): JsonResponse
    {
        $data = collect(File::files(app_path('Enums')))
            ->map(fn ($file): string => 'App\\Enums\\'.$file->getFilenameWithoutExtension())
            ->filter(fn (string $class): bool => enum_exists($class) && method_exists($class, 'options'))
            ->sort()
            ->map(fn (string $class): array => [
                'type' => 'enums',
                'id' => Str::snake(class_basename($class)),
                'attributes' => [
                    'options' => collect($class::options())
                        ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                        ->values()
                        ->all(),
                ],
            ])
            ->values()
            ->all();

        return new JsonResponse(['data' => $data], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
