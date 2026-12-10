<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\AuditCategory;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Queries\School\SchoolAuditQuery;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use App\Support\SchoolAuditCategory;
use App\Support\SchoolAuditPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * School portal · audit log (/school/audit). Read-only by design: there is no route that edits or
 * deletes an event, for any role; rows are written only by the other services, and the database
 * itself refuses UPDATE / DELETE (see the 2026_12_10_000600 migration).
 */
class AuditController extends Controller
{
    public const EXPORT_MAX_ROWS = 50000;

    public function __construct(private SchoolAuditQuery $audit) {}

    /**
     * ?period=today|7d (default)|30d|all, or from / to.
     */
    public function stats(Request $request): JsonResponse
    {
        $school = $this->context()->school();
        [$query, $period] = $this->audit->filter($this->visible(), $request->only(['period', 'from', 'to']), $school);
        $byCategory = (clone $query)->groupBy('school_category')->pluck(DB::raw('count(*)'), 'school_category');
        $today = Carbon::now($school->timezone ?: config('app.timezone'))->startOfDay()->utc();

        return $this->json(['type' => 'audit-stats', 'id' => $period, 'attributes' => [
            'period' => $period,
            'total' => (int) $byCategory->sum(),
            'today' => $this->visible()->where('occurred_at', '>=', $today)->count(),
            'by_system' => (int) ($byCategory[SchoolAuditCategory::SYSTEM] ?? 0),
            'by_category' => collect(SchoolAuditCategory::ALL)->mapWithKeys(fn (string $c): array => [$c => (int) ($byCategory[$c] ?? 0)])->all(),
        ]]);
    }

    /**
     * Newest first, cursor pages: page[size] (default 25, max 100), page[cursor] from
     * meta.page.next_cursor. filter[search|category|period|from|to|actor].
     */
    public function index(Request $request): JsonResponse
    {
        $school = $this->context()->school();
        [$query, $period] = $this->audit->filter($this->visible(), (array) $request->query('filter', []), $school);
        $total = (clone $query)->count();
        $size = max(1, min((int) $request->input('page.size', 25), 100));
        $page = $query->with('actor:id,name,gender')->orderByDesc('occurred_at')->orderByDesc('id')
            ->cursorPaginate($size, ['audit_logs.*'], 'page[cursor]', $request->input('page.cursor'));

        return new JsonResponse([
            'data' => collect($page->items())->map(fn (AuditLog $log): array => SchoolAuditPresenter::row($log))->all(),
            'meta' => [
                'total' => $total,
                'period' => $period,
                'page' => ['size' => $size, 'next_cursor' => $page->nextCursor()?->encode(), 'prev_cursor' => $page->previousCursor()?->encode()],
            ],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * The «من» dropdown: everyone with events the viewer may see, plus «النظام».
     */
    public function actors(): JsonResponse
    {
        $ids = $this->visible()->whereNotNull('actor_id')->distinct()->pluck('actor_id');
        $users = User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'gender']);

        return $this->json([
            ['id' => 'system', 'type' => 'system', 'name' => __('audit.system'), 'gender' => null],
            ...$users->map(fn (User $u): array => ['id' => $u->id, 'type' => 'user', 'name' => $u->name, 'gender' => $u->gender])->all(),
        ]);
    }

    /**
     * The dictionary: every school action key, its category and the neutral sentence, for the
     * client to build gendered sentences and labels.
     */
    public function actions(): JsonResponse
    {
        $keys = collect((array) Lang::get('audit'))->keys()->filter(fn ($k) => str_starts_with((string) $k, 'school.'))->values();

        return $this->json([
            'categories' => array_map(fn (string $c): array => ['value' => $c, 'label' => __('school_audit.categories.'.$c)], SchoolAuditCategory::ALL),
            'actions' => $keys->map(fn (string $k): array => [
                'key' => $k,
                'category' => SchoolAuditCategory::for($k, 1),
                'sentence' => SchoolAuditPresenter::template($k),
            ])->all(),
        ]);
    }

    /**
     * { filters } → CSV of what the page shows (UTF-8 with BOM, opens in Excel). The export is
     * itself recorded in the log.
     */
    public function export(Request $request): StreamedResponse
    {
        $school = $this->context()->school();
        $filters = (array) $request->input('filters', []);
        [$query, $period] = $this->audit->filter($this->visible(), $filters, $school);
        $rows = $query->with('actor:id,name,gender')->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::EXPORT_MAX_ROWS)->get();
        $tz = $school->timezone ?: config('app.timezone');

        Audit::record('school.audit_exported', AuditCategory::Access, null, __('school_audit.periods.'.$period), [
            'period' => $period, 'filters' => $filters, 'rows' => $rows->count(),
        ], $school->id);

        return response()->streamDownload(function () use ($rows, $tz): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [__('school_audit.export.time'), __('school_audit.export.actor'), __('school_audit.export.category'), __('school_audit.export.action'), __('school_audit.export.details')]);
            foreach ($rows as $log) {
                $row = SchoolAuditPresenter::row($log)['attributes'];
                $details = collect($row['params'])->except('target')->filter(fn ($v) => $v !== null && $v !== '')
                    ->map(fn ($v, $k) => $k.': '.(is_bool($v) ? ($v ? 'true' : 'false') : $v))->implode(' · ');
                fputcsv($out, [
                    $log->occurred_at?->copy()->setTimezone($tz)->format('Y-m-d H:i:s'),
                    $row['actor']['name'],
                    __('school_audit.categories.'.$row['category']),
                    $row['sentence'],
                    $details,
                ]);
            }
            fclose($out);
        }, 'audit-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return Builder<AuditLog>
     */
    private function visible(): Builder
    {
        $context = $this->context();

        return $this->audit->visible($context->school(), $context->member);
    }

    private function json(mixed $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
