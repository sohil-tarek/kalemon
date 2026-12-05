<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Imports\ManageImports;
use App\Enums\ImportGoal;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Imports\StoreImportRequest;
use App\Http\Resources\ExcelImportResource;
use App\Models\Course;
use App\Models\ExcelImport;
use App\Services\Import\CourseWorkbook;
use App\Support\JsonApiPagination;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * "رفع كورس من إكسل": template download, upload, check, import (always into a new draft version).
 */
class ImportController extends Controller
{
    /**
     * Filters: filter[status], filter[goal], filter[course_id]. Newest first.
     */
    #[Authorize('viewAny', ExcelImport::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $imports = QueryBuilder::for(ExcelImport::query()->with('file'))
            ->allowedFilters(AllowedFilter::exact('status'), AllowedFilter::exact('goal'), AllowedFilter::exact('course_id'))
            ->allowedSorts('created_at')
            ->defaultSort('-created_at');

        return ExcelImportResource::collection(JsonApiPagination::paginate($imports, $request));
    }

    /**
     * The template workbook. ?goal=update_course leaves out the course sheet.
     */
    #[Authorize('create', ExcelImport::class)]
    public function template(Request $request, XlsxWriter $writer): Response
    {
        $forUpdate = $request->query('goal') === ImportGoal::UpdateCourse->value;
        $contents = $writer->build(CourseWorkbook::template(! $forUpdate));

        return response($contents, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="kalemon-course-template.xlsx"',
        ]);
    }

    /**
     * Upload and check. 201 with the report either way (status validated or failed_validation).
     */
    #[Authorize('create', ExcelImport::class)]
    public function store(StoreImportRequest $request, ManageImports $imports): JsonResponse
    {
        $course = $request->filled('course_id') ? Course::query()->findOrFail($request->integer('course_id')) : null;
        $import = $imports->upload($request->file('file'), $request->enum('goal', ImportGoal::class), $course);

        return (new ExcelImportResource($import))->response()->setStatusCode(201);
    }

    #[Authorize('view', 'import')]
    public function show(ExcelImport $import): ExcelImportResource
    {
        return new ExcelImportResource($import);
    }

    /**
     * Check the file again (e.g. after the course changed).
     */
    #[Authorize('update', 'import')]
    public function check(ExcelImport $import, ManageImports $imports): ExcelImportResource
    {
        return new ExcelImportResource($imports->check($import));
    }

    /**
     * Import into a new draft version. 409 IMPORT_NOT_VALIDATED / IMPORT_ALREADY_APPLIED;
     * 422 IMPORT_NOT_VALIDATED (with meta.report) when the re-check finds errors.
     */
    #[Authorize('update', 'import')]
    public function apply(ExcelImport $import, ManageImports $imports): ExcelImportResource
    {
        return new ExcelImportResource($imports->apply($import));
    }

    #[Authorize('delete', 'import')]
    public function destroy(ExcelImport $import, ManageImports $imports): Response
    {
        $imports->delete($import);

        return response()->noContent();
    }
}
