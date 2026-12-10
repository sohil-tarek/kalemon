<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageGroups;
use App\Enums\AuditCategory;
use App\Enums\GroupTeacherRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\GroupResource;
use App\Models\LearnerGroup;
use App\Queries\School\GroupQuery;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk actions on the selected groups. Partial success: `meta.succeeded`, `meta.failed`
 * [{id, reason}] — not_found, archived.
 */
class GroupBulkController extends Controller
{
    public function __construct(private GroupQuery $groups) {}

    /**
     * { group_ids, teacher_id, role? (lead default | assistant) } — the same service as the
     * teachers page's "assign to group".
     */
    public function assignTeacher(Request $request, ManageGroups $manage): JsonResponse
    {
        $ids = $this->ids($request, ['teacher_id' => ['required', 'integer'], 'role' => ['sometimes', 'in:lead,assistant']]);
        $teacher = ManageGroups::usableTeacher($this->context()->schoolId(), $request->integer('teacher_id'))
            ?? throw ValidationException::withMessages(['teacher_id' => __('school.group_teacher_unusable')]);
        $role = GroupTeacherRole::from($request->input('role', 'lead'));

        return $this->each($ids, fn (LearnerGroup $g) => $manage->assignTeacher($g, $teacher, $role, $this->context()->school()));
    }

    public function archive(Request $request, ManageGroups $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (LearnerGroup $g) => $manage->archive($g, $this->context()->school()));
    }

    /**
     * Students of each deleted group become «بلا مجموعة» in its course (progress kept).
     */
    public function delete(Request $request, ManageGroups $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (LearnerGroup $g) => $manage->delete($g, $this->context()->school()));
    }

    /**
     * Visible columns only: group, course, teacher, learning mode, students, status.
     */
    public function export(Request $request): Response
    {
        $ids = $this->ids($request, ['format' => ['sometimes', 'in:csv,xlsx']]);
        [$found] = $this->select($ids);
        $headers = __('school.group_export_columns');
        $rows = $found->map(function (LearnerGroup $group) use ($request): array {
            $a = (new GroupResource($group))->toAttributes($request);

            return [
                $a['name'],
                $a['course']['name'],
                $a['lead_teacher']['name'] ?? __('school.no_teacher'),
                __('school.modes.'.$a['learning_mode']),
                $a['students_count'],
                __('school.group_status.'.$a['status']),
            ];
        })->values()->all();

        Audit::record('school.groups_exported', AuditCategory::Institutions, null, (string) count($rows), [
            'group_ids' => $found->pluck('id')->all(),
        ], $this->context()->schoolId());

        $name = 'groups-'.now()->format('Y-m-d');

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

        return response((new XlsxWriter)->build([__('school.group_export_sheet') => [$headers, ...$rows]]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
        ]);
    }

    /**
     * @param  array<string, array<int, string>>  $extra
     * @return list<int>
     */
    private function ids(Request $request, array $extra = []): array
    {
        $request->validate([
            'group_ids' => ['required', 'array', 'min:1', 'max:500'],
            'group_ids.*' => ['integer', 'distinct'],
            ...$extra,
        ], [], __('school.group_attributes'));

        return array_values(array_map('intval', $request->input('group_ids')));
    }

    /**
     * @param  list<int>  $ids
     */
    private function each(array $ids, \Closure $action): JsonResponse
    {
        [$found, $failed] = $this->select($ids);
        $done = [];

        foreach ($found as $group) {
            try {
                $action($group);
                $done[] = $group->id;
            } catch (BusinessRuleException $e) {
                $failed[] = ['id' => $group->id, 'reason' => $e->errorCode === 'GROUP_ARCHIVED' ? 'archived' : strtolower($e->errorCode), 'message' => $e->detail()];
            }
        }

        return new JsonResponse(['meta' => ['succeeded' => $done, 'failed' => array_values($failed)]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: Collection<int, LearnerGroup>, 1: list<array{id: int, reason: string}>}
     */
    private function select(array $ids): array
    {
        $found = $this->groups->base($this->context()->school())->whereKey($ids)->orderBy('learner_groups.id')->get();
        $missing = array_values(array_diff($ids, $found->pluck('id')->all()));

        return [$found, array_map(fn (int $id): array => ['id' => $id, 'reason' => 'not_found'], $missing)];
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
