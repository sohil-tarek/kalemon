<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageParents;
use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\ParentResource;
use App\Models\InstitutionGuardian;
use App\Models\Learner;
use App\Queries\School\ParentQuery;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk actions on the selected guardians. Partial success with a reason per failure: not_found,
 * has_children, has_activity, already_linked, disabled.
 */
class ParentBulkController extends Controller
{
    private const REASONS = [
        'PARENT_HAS_CHILDREN' => 'has_children',
        'PARENT_HAS_ACTIVITY' => 'has_activity',
        'PARENT_ALREADY_LINKED' => 'already_linked',
        'PARENT_DISABLED' => 'disabled',
    ];

    public function __construct(private ParentQuery $parents) {}

    /**
     * { parent_ids, student_id } — links every selected guardian to one student (e.g. the father
     * and the mother of the same child).
     */
    public function linkStudent(Request $request, ManageParents $manage): JsonResponse
    {
        $ids = $this->ids($request, ['student_id' => ['required', 'integer', Rule::exists('learners', 'id')->where('institution_id', $this->context()->schoolId())]]);
        $learner = Learner::query()->findOrFail($request->integer('student_id'));

        return $this->each($ids, fn (InstitutionGuardian $row) => $manage->linkLearner($row, $learner, $this->context()->school()));
    }

    public function enable(Request $request, ManageParents $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionGuardian $row) => $manage->enable($row, $this->context()->school()));
    }

    public function disable(Request $request, ManageParents $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionGuardian $row) => $manage->disable($row, $this->context()->school()));
    }

    public function delete(Request $request, ManageParents $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionGuardian $row) => $manage->delete($row, $this->context()->school()));
    }

    /**
     * Reminds every selected guardian who is not linked yet (invitation or confirmation email).
     */
    public function resendInvite(Request $request, ManageParents $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionGuardian $row) => $manage->resendInvite($row, $this->context()->school()));
    }

    /**
     * Visible columns only: name, email, children, link status, last login, date added, source.
     */
    public function export(Request $request): Response
    {
        $ids = $this->ids($request, ['format' => ['sometimes', 'in:csv,xlsx']]);
        [$found] = $this->select($ids);
        request()->attributes->set('parent_children', $this->parents->children($this->context()->school(), $found->pluck('guardian_id')->all()));
        $headers = __('school.parent_export_columns');
        $rows = $found->map(function (InstitutionGuardian $row) use ($request): array {
            $a = (new ParentResource($row))->toAttributes($request);

            return [
                $a['full_name'],
                $a['email'],
                collect($a['children'])->pluck('student_name')->implode('، '),
                __('school.parent_link_status.'.$a['link_status']),
                $a['last_login_at'] ?? __('school.never_logged_in'),
                $a['created_at'],
                __('enums.guardian_source.'.$a['source']),
            ];
        })->values()->all();

        Audit::record('school.parents_exported', AuditCategory::Access, null, (string) count($rows), [
            'parent_ids' => $found->pluck('id')->all(),
        ], $this->context()->schoolId());

        $name = 'parents-'.now()->format('Y-m-d');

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

        return response((new XlsxWriter)->build([__('school.parent_export_sheet') => [$headers, ...$rows]]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
        ]);
    }

    /**
     * @param  array<string, array<int, mixed>>  $extra
     * @return list<int>
     */
    private function ids(Request $request, array $extra = []): array
    {
        $request->validate([
            'parent_ids' => ['required', 'array', 'min:1', 'max:500'],
            'parent_ids.*' => ['integer', 'distinct'],
            ...$extra,
        ], [], __('school.parent_attributes'));

        return array_values(array_map('intval', $request->input('parent_ids')));
    }

    /**
     * @param  list<int>  $ids
     */
    private function each(array $ids, \Closure $action): JsonResponse
    {
        [$found, $failed] = $this->select($ids);
        $done = [];

        foreach ($found as $row) {
            try {
                $action($row);
                $done[] = $row->id;
            } catch (BusinessRuleException $e) {
                $failed[] = ['id' => $row->id, 'reason' => self::REASONS[$e->errorCode] ?? strtolower($e->errorCode), 'message' => $e->detail()];
            }
        }

        return new JsonResponse(['meta' => ['succeeded' => $done, 'failed' => array_values($failed)]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: Collection<int, InstitutionGuardian>, 1: list<array{id: int, reason: string}>}
     */
    private function select(array $ids): array
    {
        $found = $this->parents->base($this->context()->school())->whereKey($ids)->orderBy('institution_guardians.id')->get();
        $missing = array_values(array_diff($ids, $found->pluck('id')->all()));

        return [$found, array_map(fn (int $id): array => ['id' => $id, 'reason' => 'not_found'], $missing)];
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
