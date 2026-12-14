<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\UpdateSchoolSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\UpdateSchoolSettingsRequest;
use App\Models\Institution;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolSettingsCatalog;
use App\Services\Portal\SchoolSettingsView;
use App\Support\SchoolLogo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * School portal · settings (/school/settings). The school id is the session school.
 */
class SchoolSettingsController extends Controller
{
    public function __construct(
        private SchoolSettingsView $view,
        private UpdateSchoolSettings $update,
    ) {}

    public function show(): JsonResponse
    {
        $context = app(SchoolContext::class);

        return $this->data($this->view->page($context->school(), $context->member));
    }

    public function timezones(): JsonResponse
    {
        return $this->data(SchoolSettingsCatalog::timezones());
    }

    public function seats(): JsonResponse
    {
        return $this->data($this->view->seats(app(SchoolContext::class)->school()));
    }

    public function update(UpdateSchoolSettingsRequest $request): JsonResponse
    {
        return $this->data($this->update->update($this->school(), $request->identity()));
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => __('school_settings.logo_required')]);
        }

        $stored = SchoolLogo::store($file);

        try {
            return $this->data($this->update->replaceLogo($this->school(), $stored));
        } catch (\Throwable $exception) {
            SchoolLogo::delete($stored['disk'], $stored['path']);

            throw $exception;
        }
    }

    public function deleteLogo(): JsonResponse
    {
        return $this->data($this->update->removeLogo($this->school()));
    }

    private function school(): Institution
    {
        return app(SchoolContext::class)->school();
    }

    private function data(mixed $data): JsonResponse
    {
        return new JsonResponse(['data' => $data]);
    }
}
