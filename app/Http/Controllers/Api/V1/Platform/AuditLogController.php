<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Enums\AuditCategory;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Queries\AuditLogQuery;
use App\Support\Audit;
use App\Support\JsonApiPagination;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * سجل التدقيق: read-only list and CSV export (rule 19 — there is no edit or delete).
 */
class AuditLogController extends Controller
{
    /**
     * Newest first. Filters: filter[category], filter[action], filter[actor_id], filter[target_type]
     * (e.g. course, institution, excel_import), filter[target_id], filter[from] / filter[to] (dates),
     * filter[search] (target label).
     */
    #[Authorize('viewAny', AuditLog::class)]
    public function index(Request $request, AuditLogQuery $query): AnonymousResourceCollection
    {
        return AuditLogResource::collection(JsonApiPagination::paginate($query->build($request), $request, JsonApiPagination::PLATFORM_LIST_SIZE));
    }

    /**
     * The same filters as the list, as a UTF-8 CSV that opens correctly in Excel. The export itself is logged.
     */
    #[Authorize('viewAny', AuditLog::class)]
    public function export(Request $request, AuditLogQuery $query): StreamedResponse
    {
        $rows = $query->build($request);
        Audit::record('audit_log.exported', AuditCategory::Access, null, null, ['filters' => $request->query('filter', [])]);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['occurred_at', 'category', 'action', 'sentence', 'actor', 'target_type', 'target_id', 'target_label', 'metadata', 'ip_address']);

            foreach ($rows->lazy(500) as $log) {
                fputcsv($out, [
                    $log->occurred_at?->toIso8601ZuluString(),
                    $log->category->value,
                    $log->action,
                    AuditLogQuery::sentence($log),
                    $log->actor?->name,
                    AuditLogQuery::targetKind($log->target_type),
                    $log->target_id,
                    $log->target_label,
                    $log->metadata === null ? null : json_encode($log->metadata, JSON_UNESCAPED_UNICODE),
                    $log->ip_address,
                ]);
            }

            fclose($out);
        }, 'audit-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
