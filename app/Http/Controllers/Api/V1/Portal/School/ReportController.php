<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\AuditCategory;
use App\Http\Controllers\Controller;
use App\Services\Portal\SchoolContext;
use App\Services\Reports\ReportBuilder;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportScope;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * School portal · reports page (/school/reports): catalog, one report, export.
 */
class ReportController extends Controller
{
    public function __construct(private ReportBuilder $reports) {}

    public function catalog(): JsonResponse
    {
        return new JsonResponse(['data' => array_map(fn (array $r): array => [
            'type' => 'reports',
            'id' => $r['report_id'],
            'attributes' => $r,
        ], $this->reports->catalog(app(SchoolContext::class)->member))], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * The options of the filter bar, already limited to what this member may see (their scope).
     */
    public function filters(): JsonResponse
    {
        $scope = $this->scope([]);
        $groups = $scope->groups()->with(['course:id,name,is_pinned', 'teachers.user:id,name'])->orderBy('learner_groups.name')->get();
        $teachers = $groups->flatMap(fn ($g) => $g->teachers->filter(fn ($t) => $t->pivot->role === 'lead'))->unique('id')
            ->map(fn ($t): array => ['id' => $t->id, 'name' => $t->user?->name])->sortBy('name')->values();

        return new JsonResponse(['data' => [
            'type' => 'report-filters',
            'id' => (string) $scope->school->id,
            'attributes' => [
                'periods' => array_map(fn (string $p): array => ['value' => $p, 'label' => __('reports.periods.'.$p)], ReportFilters::PERIODS),
                'default_period' => 'last_30_days',
                'courses' => $groups->pluck('course')->filter()->unique('id')->sortBy([['is_pinned', 'desc'], ['name', 'asc']])->map(fn ($c): array => ['id' => $c->id, 'name' => $c->name])->values(),
                'groups' => $groups->map(fn ($g): array => ['id' => $g->id, 'name' => $g->name, 'course_id' => $g->course_id])->values(),
                'teachers' => $teachers,
                'modes' => array_map(fn (string $m): array => ['value' => $m, 'label' => __('school.modes.'.$m)], ['class', 'hybrid', 'self']),
                'is_scoped' => $scope->isScoped(),
                'pdf_available' => ReportExporter::pdfAvailable(),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Query: period, course, group, teacher, mode (`all` = no filter); R-36 also `limit`.
     */
    public function show(Request $request, string $report): JsonResponse
    {
        $data = $this->reports->build($report, $this->scope($request->query()), (int) $request->query('limit', 10));

        return new JsonResponse(['data' => ['type' => 'report-results', 'id' => $report, 'attributes' => $data]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * { format: xlsx | pdf, filters: {…} } — the report as shown, as a file.
     */
    public function export(Request $request, string $report, ReportExporter $exporter): Response
    {
        $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])], 'filters' => ['sometimes', 'array']]);
        $data = $this->reports->build($report, $this->scope((array) $request->input('filters', [])));
        $file = $exporter->export($data, $request->input('format'));

        Audit::record('school.report_exported', AuditCategory::Access, null, $report, [
            'format' => $request->input('format'),
            'filters' => $data['applied_filters'],
        ], app(SchoolContext::class)->schoolId());

        return response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function scope(array $input): ReportScope
    {
        $context = app(SchoolContext::class);

        return new ReportScope($context->school(), $context->member, ReportFilters::from($input));
    }
}
