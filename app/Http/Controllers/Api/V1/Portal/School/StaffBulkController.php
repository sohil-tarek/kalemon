<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageStaff;
use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\StaffResource;
use App\Models\InstitutionMember;
use App\Queries\School\StaffQuery;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\StaffScope;
use App\Support\Audit;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk actions on the selected staff. Partial success with a reason per failure: not_found,
 * managed_by_platform, role_escalation, self, last_full_permissions, has_logged_in, seats_exceeded.
 */
class StaffBulkController extends Controller
{
    private const REASONS = [
        'STAFF_MANAGED_BY_PLATFORM' => 'managed_by_platform',
        'ROLE_ESCALATION' => 'role_escalation',
        'CANNOT_ACT_ON_SELF' => 'self',
        'LAST_FULL_PERMISSIONS' => 'last_full_permissions',
        'STAFF_HAS_LOGGED_IN' => 'has_logged_in',
        'SEATS_EXCEEDED' => 'seats_exceeded',
    ];

    public function __construct(private StaffQuery $staff) {}

    /**
     * { staff_ids: [...], scope: {type, values} }
     */
    public function changeScope(Request $request, ManageStaff $manage): JsonResponse
    {
        $ids = $this->ids($request, ['scope' => ['required', 'array'], 'scope.type' => ['required', 'string'], 'scope.values' => ['sometimes', 'array']]);
        $scope = StaffScope::normalise((array) $request->input('scope'), $this->context()->school());

        if (is_string($scope)) {
            throw ValidationException::withMessages(['scope' => __('school.scope.invalid_'.$scope)]);
        }

        return $this->each($ids, fn (InstitutionMember $m) => $manage->changeScope($m, $scope, $this->context()->member, $this->context()->school()));
    }

    public function enable(Request $request, ManageStaff $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionMember $m) => $manage->enable($m, $this->context()->member, $this->context()->school()));
    }

    public function disable(Request $request, ManageStaff $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionMember $m) => $manage->disable($m, $this->context()->member, $this->context()->school()));
    }

    public function delete(Request $request, ManageStaff $manage): JsonResponse
    {
        return $this->each($this->ids($request), fn (InstitutionMember $m) => $manage->delete($m, $this->context()->member, $this->context()->school()));
    }

    /**
     * Visible columns only: name, email, role, scope, delegated permissions, status, last login,
     * date added, source. `format`: xlsx (default) or csv.
     */
    public function export(Request $request): Response
    {
        $ids = $this->ids($request, ['format' => ['sometimes', 'in:csv,xlsx']]);
        [$found] = $this->select($ids);
        $headers = __('school.staff_export_columns');
        $rows = $found->map(function (InstitutionMember $member) use ($request): array {
            $a = (new StaffResource($member))->toAttributes($request);

            return [
                $a['full_name'],
                $a['email'],
                $a['role_label'],
                $a['scope']['label'],
                $a['has_all_permissions'] ? __('school.delegations.all') : collect($a['delegated_permissions'])->pluck('label')->implode('، '),
                __('school.staff_status.'.$a['status']),
                $a['last_login_at'] ?? __('school.never_logged_in'),
                $a['created_at'],
                __('enums.member_source.'.$a['source']),
            ];
        })->values()->all();

        Audit::record('school.staff_exported', AuditCategory::Access, null, (string) count($rows), [
            'staff_ids' => $found->pluck('id')->all(),
        ], $this->context()->schoolId());

        $name = 'staff-'.now()->format('Y-m-d');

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

        return response((new XlsxWriter)->build([__('school.staff_export_sheet') => [$headers, ...$rows]]), 200, [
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
            'staff_ids' => ['required', 'array', 'min:1', 'max:500'],
            'staff_ids.*' => ['integer', 'distinct'],
            ...$extra,
        ], [], __('school.staff_attributes'));

        return array_values(array_map('intval', $request->input('staff_ids')));
    }

    /**
     * @param  list<int>  $ids
     */
    private function each(array $ids, \Closure $action): JsonResponse
    {
        [$found, $failed] = $this->select($ids);
        $done = [];

        foreach ($found as $member) {
            try {
                $action($member);
                $done[] = $member->id;
            } catch (BusinessRuleException $e) {
                $failed[] = ['id' => $member->id, 'reason' => self::REASONS[$e->errorCode] ?? strtolower($e->errorCode), 'message' => $e->detail()];
            }
        }

        return new JsonResponse(['meta' => ['succeeded' => $done, 'failed' => array_values($failed)]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: Collection<int, InstitutionMember>, 1: list<array{id: int, reason: string}>}
     */
    private function select(array $ids): array
    {
        $found = $this->staff->base($this->context()->school())->whereKey($ids)->orderBy('institution_members.id')->get();
        $missing = array_values(array_diff($ids, $found->pluck('id')->all()));

        return [$found, array_map(fn (int $id): array => ['id' => $id, 'reason' => 'not_found'], $missing)];
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
