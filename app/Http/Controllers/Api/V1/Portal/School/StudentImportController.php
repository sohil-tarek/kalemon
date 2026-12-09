<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Http\Controllers\Controller;
use App\Models\StudentImport;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\StudentImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Students from a file: upload → validate → commit.
 */
class StudentImportController extends Controller
{
    public function __construct(private StudentImporter $importer) {}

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
            'mapping' => ['sometimes', 'array:'.implode(',', StudentImporter::FIELDS)],
            'mapping.*' => ['nullable', 'integer', 'min:0'],
        ]);

        return $this->respond($this->importer->validate($this->find($import), $request->input('mapping')));
    }

    public function commit(string $import): JsonResponse
    {
        $result = $this->importer->commit($this->find($import), app(SchoolContext::class)->school());

        return $this->respond($result['import'], ['credentials' => $result['credentials']]);
    }

    private function find(string $id): StudentImport
    {
        return StudentImport::query()->where('institution_id', app(SchoolContext::class)->schoolId())->findOrFail((int) $id);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function respond(StudentImport $import, array $meta = [], int $status = 200): JsonResponse
    {
        $document = ['data' => [
            'type' => 'student-imports',
            'id' => (string) $import->id,
            'attributes' => [
                'original_name' => $import->original_name,
                'status' => $import->status->value,
                'status_label' => $import->status->label(),
                'headers' => $import->headers,
                'mapping' => $import->mapping,
                'fields' => StudentImporter::fields(),
                'required_fields' => StudentImporter::REQUIRED,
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
