<?php

namespace App\Http\Controllers\Api\V1\Portal\Guardian;

use App\Actions\School\ManageCertificates;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Services\Portal\PortalAccess;
use App\Support\CertificatePresenter;
use App\Support\CertificateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guardian portal · their children's certificates: list, PDF, share link (on / off). Downloads
 * and shares are recorded (they feed the school's KPIs).
 */
class CertificateController extends Controller
{
    public function __construct(private ManageCertificates $certificates, private PortalAccess $access) {}

    /**
     * ?child=<learner id> to narrow to one child.
     */
    public function index(Request $request): JsonResponse
    {
        $ids = $this->access->guardianChildIds($request->user());
        $rows = Certificate::query()->issued()->whereIn('learner_id', $ids)
            ->when($request->filled('child'), fn ($q) => $q->where('learner_id', $request->integer('child')))
            ->latest('issued_at')->get();

        return new JsonResponse(['data' => $rows->map(fn (Certificate $c): array => CertificatePresenter::row($c, true))->all()], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(Request $request, string $certificate): JsonResponse
    {
        return new JsonResponse(['data' => CertificatePresenter::row($this->find($request, $certificate), true)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function document(Request $request, string $certificate, CertificateRenderer $renderer): Response
    {
        return response($renderer->html($this->find($request, $certificate)), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function pdf(Request $request, string $certificate, CertificateRenderer $renderer): Response
    {
        $found = $this->find($request, $certificate);
        $content = $renderer->pdf($found);
        $this->certificates->downloaded($found, $request->user(), 'guardian');

        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.CertificateRenderer::filename($found).'"']);
    }

    public function share(Request $request, string $certificate): JsonResponse
    {
        $found = $this->certificates->share($this->find($request, $certificate), $request->user(), 'guardian');

        return new JsonResponse(['data' => CertificatePresenter::row($found, true)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function unshare(Request $request, string $certificate): JsonResponse
    {
        return new JsonResponse(['data' => CertificatePresenter::row($this->certificates->unshare($this->find($request, $certificate)), true)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function find(Request $request, string $id): Certificate
    {
        return Certificate::query()->issued()->whereIn('learner_id', $this->access->guardianChildIds($request->user()))->findOrFail((int) $id);
    }
}
