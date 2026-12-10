<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageGroups;
use App\Actions\School\ManageTeachers;
use App\Enums\AuditCategory;
use App\Enums\GroupTeacherRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\BulkStudentsRequest;
use App\Http\Resources\Portal\TeacherResource;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use App\Queries\School\TeacherQuery;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk actions on the teachers selected in the list. Partial success: `meta.succeeded` and
 * `meta.failed` [{id, reason}] — not_found, has_groups, has_logged_in, disabled.
 */
class TeacherBulkController extends Controller
{
    public function __construct(private TeacherQuery $teachers) {}

    /**
     * Same service as the groups page (ManageGroups::assignTeacher). `role`: lead (default) or
     * assistant — a group has one of each, so only the first selected teacher gets it; the others
     * fail with `one_per_role`. Disabled teachers fail with `disabled`.
     */
    public function assignGroup(BulkStudentsRequest $request, ManageGroups $groups): JsonResponse
    {
        $request->validate(['role' => ['sometimes', 'in:lead,assistant']]);
        [$found, $failed] = $this->select($request->ids());
        $group = LearnerGroup::query()->findOrFail($request->integer('group_id'));
        $role = GroupTeacherRole::from($request->input('role', 'lead'));
        $done = [];

        foreach ($found as $teacher) {
            if ($teacher->status === UserStatus::Suspended) {
                $failed[] = ['id' => $teacher->id, 'reason' => 'disabled'];
            } elseif ($done !== []) {
                $failed[] = ['id' => $teacher->id, 'reason' => 'one_per_role'];
            } else {
                $groups->assignTeacher($group, $teacher, $role, $this->context()->school());
                $done[] = $teacher->id;
            }
        }

        return $this->result($done, $failed);
    }

    public function disable(BulkStudentsRequest $request, ManageTeachers $manage): JsonResponse
    {
        return $this->each($request, fn (InstitutionMember $teacher) => $manage->disable($teacher, $this->context()->school()));
    }

    public function delete(BulkStudentsRequest $request, ManageTeachers $manage): JsonResponse
    {
        return $this->each($request, fn (InstitutionMember $teacher) => $manage->delete($teacher, $this->context()->school()));
    }

    /**
     * Visible columns only: name, email, courses, supervisor, groups, pending grading, last
     * login, date added, source. `format`: xlsx (default) or csv.
     */
    public function export(BulkStudentsRequest $request): Response
    {
        [$found] = $this->select($request->ids());
        $headers = __('school.teacher_export_columns');
        $rows = $found->map(function (InstitutionMember $teacher) use ($request): array {
            $a = (new TeacherResource($teacher))->toAttributes($request);

            return [
                $a['full_name'],
                $a['email'],
                collect($a['courses'])->pluck('name')->implode('، '),
                $a['is_supervisor'] ? __('school.yes') : __('school.no'),
                collect($a['groups'])->pluck('name')->implode('، '),
                $a['pending_grading_count'],
                $a['last_login_at'] ?? __('school.never_logged_in'),
                $a['created_at'],
                __('enums.member_source.'.$a['source']),
            ];
        })->values()->all();

        Audit::record('school.teachers_exported', AuditCategory::Institutions, null, (string) count($rows), [
            'teacher_ids' => $found->pluck('id')->all(),
        ], $this->context()->schoolId());

        $name = 'teachers-'.now()->format('Y-m-d');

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

        return response((new XlsxWriter)->build([__('school.teacher_export_sheet') => [$headers, ...$rows]]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
        ]);
    }

    private function each(BulkStudentsRequest $request, \Closure $action): JsonResponse
    {
        [$found, $failed] = $this->select($request->ids());
        $done = [];

        foreach ($found as $teacher) {
            try {
                $action($teacher);
                $done[] = $teacher->id;
            } catch (BusinessRuleException $e) {
                $failed[] = array_filter([
                    'id' => $teacher->id,
                    'reason' => $e->errorCode === 'TEACHER_HAS_GROUPS' ? 'has_groups' : 'has_logged_in',
                    'message' => $e->detail(),
                    'groups' => $e->meta['groups'] ?? null,
                ], fn ($v) => $v !== null);
            }
        }

        return $this->result($done, $failed);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: Collection<int, InstitutionMember>, 1: list<array{id: int, reason: string}>}
     */
    private function select(array $ids): array
    {
        $found = $this->teachers->base($this->context()->school())->whereKey($ids)->orderBy('institution_members.id')->get();
        $missing = array_values(array_diff($ids, $found->pluck('id')->all()));

        return [$found, array_map(fn (int $id): array => ['id' => $id, 'reason' => 'not_found'], $missing)];
    }

    /**
     * @param  list<int>  $succeeded
     * @param  list<array<string, mixed>>  $failed
     */
    private function result(array $succeeded, array $failed): JsonResponse
    {
        return new JsonResponse(['meta' => ['succeeded' => array_values($succeeded), 'failed' => array_values($failed)]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
