<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Http\Controllers\Controller;
use App\Models\SchoolImport;
use App\Services\Portal\Imports\SchoolFileImporter;
use App\Services\Portal\Imports\StudentImporter;
use App\Services\Portal\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Students from a file: upload → validate → commit. TeacherImportController reuses it.
 */
class StudentImportController extends Controller
{
    protected SchoolFileImporter $importer;

    public function __construct(StudentImporter $importer)
    {
        $this->importer = $importer;
    }

    /**
     * multipart `file`: .csv or .xlsx, up to 5 MB, header row first.
     */
    public function upload(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt,xlsx']], [], ['file' => __('school.attributes.file')]);

        $import = $this->importer->upload(app(SchoolContext::class)->school(), $request->file('file'));

        return $this->respond($import, status: 201);
    }

    /**
     * Optional body `mapping`: {field: column index} to change the suggested one.
     */
    public function validateFile(Request $request, string $import): JsonResponse
    {
        $request->validate([
            'mapping' => ['sometimes', 'array:'.implode(',', $this->importer->fields())],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
        ]);

        return $this->respond($this->importer->validate($this->find($import), $request->input('mapping')));
    }

    /**
     * A saved import, to resume it (the dashboard's «ملف استيراد فيه أخطاء» → «أكمل»): its
     * mapping, the validation report with the errors, and its status.
     */
    public function show(string $import): JsonResponse
    {
        return $this->respond($this->find($import));
    }

    public function commit(string $import): JsonResponse
    {
        $result = $this->importer->commit($this->find($import), app(SchoolContext::class)->school());

        return $this->respond($result['import'], ['credentials' => $result['credentials']]);
    }

    private function find(string $id): SchoolImport
    {
        return SchoolImport::query()
            ->where('institution_id', app(SchoolContext::class)->schoolId())
            ->where('kind', $this->importer->kind())
            ->findOrFail((int) $id);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function respond(SchoolImport $import, array $meta = [], int $status = 200): JsonResponse
    {
        $document = ['data' => [
            'type' => 'school-imports',
            'id' => (string) $import->id,
            'attributes' => [
                'original_name' => $import->original_name,
                'status' => $import->status->value,
                'status_label' => $import->status->label(),
                'headers' => $import->headers,
                'mapping' => $import->mapping,
                'kind' => $import->kind,
                'fields' => $this->importer->fieldLabels(),
                'required_fields' => $this->importer->requiredFields(),
                'preview' => $this->importer->preview($import),
                'report' => $import->report,
                'result' => $import->result,
                'created_at' => $import->created_at?->toIso8601String(),
            ],
        ]];

        if ($meta !== []) {
            $document['meta'] = $meta;
        }

        return new JsonResponse($document, $status, ['Content-Type' => 'application/vnd.api+json']);
    }
}
