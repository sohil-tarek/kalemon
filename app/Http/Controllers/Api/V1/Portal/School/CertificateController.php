<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageCertificates;
use App\Enums\AuditCategory;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Learner;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use App\Support\CertificatePresenter;
use App\Support\CertificateRenderer;
use App\Support\JsonApiPagination;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * School portal · certificates tab (/school/badges): KPIs, the issued list (paged), the approval
 * queue, the preview, PDF / share / revoke, manual excellence certificates and Excel export.
 */
class CertificateController extends Controller
{
    public function __construct(private ManageCertificates $certificates) {}

    /**
     * ?period=7d|30d (default)|90d|365d|all
     */
    public function stats(Request $request): JsonResponse
    {
        $period = $this->period($request->query('period'));

        return $this->json(['type' => 'certificate-stats', 'id' => $period, 'attributes' => $this->certificates->stats($this->context()->school(), $period)]);
    }

    /**
     * Issued certificates. filter[type]: level | course | excellence; filter[search]: student
     * name; filter[period]: 7d | 30d (default) | 90d | 365d | all; filter[status]: new |
     * downloaded | shared | revoked; filter[student]: id. Newest first, paged.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = (array) $request->query('filter', []);
        $period = $this->period($filters['period'] ?? null);
        $base = $this->filtered($filters, $period, withType: false);
        $counts = (clone $base)->groupBy('type')->pluck(DB::raw('count(*)'), 'type');

        $page = JsonApiPagination::paginate($this->applyType($base, $filters['type'] ?? null)->with('issuer:id,name')->latest('issued_at')->latest('id'), $request);

        return new JsonResponse([
            'data' => collect($page->items())->map(fn (Certificate $c): array => CertificatePresenter::row($c))->all(),
            'meta' => [
                'page' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
                'counts' => [
                    'all' => (int) $counts->sum(),
                    'level' => (int) ($counts['level_completion'] ?? 0),
                    'course' => (int) ($counts['course_completion'] ?? 0),
                    'excellence' => (int) ($counts['excellence'] ?? 0),
                ],
                'period' => $period,
            ],
            'links' => ['first' => $page->url(1), 'last' => $page->url($page->lastPage()), 'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * «بانتظار اعتمادك»: certificates teachers issued under «المعلم باعتمادي».
     */
    public function pending(): JsonResponse
    {
        $rows = Certificate::query()->where('institution_id', $this->context()->schoolId())->where('approval_status', 'pending')
            ->with('issuer:id,name')->oldest()->get();

        return $this->json($rows->map(fn (Certificate $c): array => CertificatePresenter::row($c, true))->all(), ['count' => $rows->count()]);
    }

    public function show(string $certificate): JsonResponse
    {
        return $this->json(CertificatePresenter::row($this->find($certificate)->load('issuer:id,name'), true));
    }

    /**
     * The certificate as a printable page (always available; the preview can embed it).
     */
    public function document(string $certificate, CertificateRenderer $renderer): Response
    {
        return response($renderer->html($this->find($certificate)), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function pdf(string $certificate, CertificateRenderer $renderer): Response
    {
        $found = $this->find($certificate);
        $content = $renderer->pdf($found);
        $this->certificates->downloaded($found, request()->user(), 'school');

        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.CertificateRenderer::filename($found).'"']);
    }

    public function share(string $certificate): JsonResponse
    {
        $found = $this->certificates->share($this->find($certificate), request()->user(), 'school');

        return $this->json(CertificatePresenter::row($found, true));
    }

    public function unshare(string $certificate): JsonResponse
    {
        return $this->json(CertificatePresenter::row($this->certificates->unshare($this->find($certificate)), true));
    }

    public function revoke(Request $request, string $certificate): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], [], ['reason' => __('school_badges.attributes.reason')]);

        return $this->json(CertificatePresenter::row($this->certificates->revoke($this->context()->school(), $this->find($certificate), (string) $request->input('reason')), true));
    }

    public function approve(string $certificate): JsonResponse
    {
        return $this->json(CertificatePresenter::row($this->certificates->approve($this->context()->school(), $this->find($certificate)), true));
    }

    public function reject(Request $request, string $certificate): JsonResponse
    {
        $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']], [], ['note' => __('school_badges.attributes.note')]);

        return $this->json(CertificatePresenter::row($this->certificates->reject($this->context()->school(), $this->find($certificate), (string) $request->input('note')), true));
    }

    /**
     * «إصدار شهادة تميّز»: { student_id, reason } — always type excellence, the school template.
     */
    public function store(Request $request): JsonResponse
    {
        $school = $this->context()->school();
        $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('learners', 'id')->where('institution_id', $school->id)],
            'reason' => ['required', 'string', 'min:3', 'max:480'],
        ], [], ['student_id' => __('school_badges.attributes.student'), 'reason' => __('school_badges.attributes.excellence_reason')]);

        $certificate = $this->certificates->issueExcellence($school, Learner::query()->findOrFail($request->integer('student_id')), (string) $request->input('reason'), $request->user());

        return $this->json(CertificatePresenter::row($certificate, true), [], 201);
    }

    /**
     * { filters: {type, search, period, status} } → the matching certificates as Excel.
     */
    public function export(Request $request): Response
    {
        $filters = (array) $request->input('filters', []);
        $period = $this->period($filters['period'] ?? null);
        $rows = $this->applyType($this->filtered($filters, $period, withType: false), $filters['type'] ?? null)
            ->latest('issued_at')->limit(20000)->get();

        $sheet = [[
            __('school_badges.export.student'), __('school_badges.export.group'), __('school_badges.export.type'), __('school_badges.export.title'),
            __('school_badges.export.description'), __('school_badges.export.date'), __('school_badges.export.status'), __('school_badges.export.issued_by'),
        ]];
        foreach ($rows as $c) {
            $sheet[] = [$c->student_name, $c->group_name ?? '—', __('school_badges.types.'.$c->type), $c->title, $c->description,
                $c->issued_at?->format('Y-m-d') ?? '—', __('school_badges.statuses.'.($c->revoked_at !== null ? 'revoked' : $c->status)), __('school_badges.issuers.'.$c->issued_by_type)];
        }

        Audit::record('school.certificates_exported', AuditCategory::Content, null, (string) count($rows), ['filters' => $filters], $this->context()->schoolId());

        return response((new XlsxWriter)->build([__('school_badges.export.sheet') => $sheet]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="certificates-'.now()->format('Y-m-d').'.xlsx"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Certificate>
     */
    private function filtered(array $filters, string $period, bool $withType): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = $filters['status'] ?? null;

        return Certificate::query()
            ->where('institution_id', $this->context()->schoolId())
            ->where('approval_status', 'approved')->whereNotNull('issued_at')
            ->when($status === 'revoked', fn (Builder $q) => $q->whereNotNull('revoked_at'), fn (Builder $q) => $q->whereNull('revoked_at'))
            ->when(in_array($status, ['new', 'downloaded', 'shared'], true), fn (Builder $q) => $q->where('status', $status))
            ->when(ManageCertificates::since($period) !== null, fn (Builder $q) => $q->where('issued_at', '>=', ManageCertificates::since($period)))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('student_name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('group_name', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->when(isset($filters['student']), fn (Builder $q) => $q->where('learner_id', (int) $filters['student']));
    }

    /**
     * @param  Builder<Certificate>  $query
     * @return Builder<Certificate>
     */
    private function applyType(Builder $query, mixed $type): Builder
    {
        $full = Certificate::SHORT[$type] ?? (in_array($type, Certificate::TYPES, true) ? $type : null);

        return $full === null ? $query : $query->where('type', $full);
    }

    private function period(mixed $value): string
    {
        return $value === 'all' || isset(ManageCertificates::PERIODS[$value]) ? (string) $value : '30d';
    }

    private function find(string $id): Certificate
    {
        return Certificate::query()->where('institution_id', $this->context()->schoolId())->findOrFail((int) $id);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function json(mixed $data, array $meta = [], int $status = 200): JsonResponse
    {
        return new JsonResponse($meta ? ['data' => $data, 'meta' => $meta] : ['data' => $data], $status, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
