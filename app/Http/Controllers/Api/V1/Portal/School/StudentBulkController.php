<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageStudents;
use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\BulkStudentsRequest;
use App\Http\Resources\Portal\StudentResource;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Queries\School\StudentQuery;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk actions on the students selected in the list. Ids that are not students of this school
 * are reported in `failed` (reason `not_found`) and never touched.
 */
class StudentBulkController extends Controller
{
    public function __construct(private StudentQuery $students) {}

    /**
     * Each student joins the group and leaves any other group of the same course.
     */
    public function moveGroup(BulkStudentsRequest $request, ManageStudents $manage): JsonResponse
    {
        [$found, $failed] = $this->select($request->ids());
        $group = LearnerGroup::query()->findOrFail($request->integer('group_id'));

        if ($found->isNotEmpty()) {
            $manage->moveToGroup($found, $group, $this->context()->school());
        }

        return $this->result($found->pluck('id')->all(), $failed);
    }

    public function disable(BulkStudentsRequest $request, ManageStudents $manage): JsonResponse
    {
        [$found, $failed] = $this->select($request->ids());

        foreach ($found as $learner) {
            $manage->disable($learner, $this->context()->school());
        }

        return $this->result($found->pluck('id')->all(), $failed);
    }

    /**
     * Partial success: students who already logged in are kept (reason `has_logged_in`).
     */
    public function delete(BulkStudentsRequest $request, ManageStudents $manage): JsonResponse
    {
        [$found, $failed] = $this->select($request->ids());
        $deleted = [];

        foreach ($found as $learner) {
            try {
                $manage->delete($learner, $this->context()->school());
                $deleted[] = $learner->id;
            } catch (BusinessRuleException $e) {
                $failed[] = ['id' => $learner->id, 'reason' => 'has_logged_in', 'message' => $e->detail()];
            }
        }

        return $this->result($deleted, $failed);
    }

    /**
     * The table's columns only: name, email, groups, courses + learning mode, guardian, last
     * login, date added. `format`: xlsx (default) or csv.
     */
    public function export(BulkStudentsRequest $request): Response
    {
        [$found] = $this->select($request->ids());
        $headers = __('school.export_columns');
        $rows = $found->map(function (Learner $learner) use ($request): array {
            $attributes = (new StudentResource($learner))->toAttributes($request);
            $parent = $attributes['parent'];

            return [
                $attributes['full_name'],
                $attributes['email'],
                collect($attributes['enrollments'])->pluck('group_name')->filter()->implode('، '),
                collect($attributes['enrollments'])->map(fn (array $e): string => $e['course_name'].' · '.__('school.modes.'.$e['learning_mode']))->implode('، '),
                __('school.parent_status.'.$parent['status']).($parent['name'] ? ' · '.$parent['name'] : ''),
                $attributes['last_login_at'] ?? __('school.never_logged_in'),
                $attributes['created_at'],
            ];
        })->values()->all();

        Audit::record('school.students_exported', AuditCategory::Institutions, null, (string) count($rows), [
            'student_ids' => $found->pluck('id')->all(),
        ], $this->context()->schoolId());

        $name = 'students-'.now()->format('Y-m-d');

        if ($request->input('format') === 'csv') {
            return response()->streamDownload(function () use ($headers, $rows): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $headers);
                foreach ($rows as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=utf-8']);
        }

        return response((new XlsxWriter)->build([__('school.export_sheet') => [$headers, ...$rows]]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
        ]);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: Collection<int, Learner>, 1: list<array{id: int, reason: string}>}
     */
    private function select(array $ids): array
    {
        $found = $this->students->base($this->context()->school())->whereKey($ids)->orderBy('learners.name')->get();
        $missing = array_values(array_diff($ids, $found->pluck('id')->all()));

        return [$found, array_map(fn (int $id): array => ['id' => $id, 'reason' => 'not_found'], $missing)];
    }

    /**
     * @param  list<int>  $succeeded
     * @param  list<array<string, mixed>>  $failed
     */
    private function result(array $succeeded, array $failed): JsonResponse
    {
        return new JsonResponse(['meta' => [
            'succeeded' => array_values($succeeded),
            'failed' => array_values($failed),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
