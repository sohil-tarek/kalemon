<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Actions\School\ManageCertificates;
use App\Http\Controllers\Controller;
use App\Services\Portal\StudentAchievements;
use App\Support\CertificatePresenter;
use App\Support\CertificateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AchievementController extends Controller
{
    use StudentJson;

    public function __construct(
        private StudentAchievements $achievements,
        private ManageCertificates $certificates,
    ) {}

    public function progress(Request $request): JsonResponse
    {
        $learner = $this->learner($request);

        return $this->json('student_progress', $learner->id, $this->achievements->progress($learner));
    }

    public function certificates(Request $request): JsonResponse
    {
        $rows = $this->achievements->certificates($this->learner($request))
            ->map(fn ($certificate): array => CertificatePresenter::row($certificate, true))
            ->all();

        return $this->list($rows);
    }

    public function download(Request $request, string $certificate, CertificateRenderer $renderer): Response
    {
        $found = $this->achievements->certificate($this->learner($request), $certificate);
        $content = $renderer->pdf($found);
        $this->certificates->downloaded($found, $request->user(), 'student');

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.CertificateRenderer::filename($found).'"',
        ]);
    }

    public function share(Request $request, string $certificate): JsonResponse
    {
        $found = $this->certificates->share(
            $this->achievements->certificate($this->learner($request), $certificate),
            $request->user(),
            'student',
        );

        return new JsonResponse(['data' => CertificatePresenter::row($found, true)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function report(Request $request): JsonResponse
    {
        $period = $request->query('period', 'month');
        $period = is_string($period) ? $period : 'month';

        return $this->json('student_report', $period, $this->achievements->report($this->learner($request), $period));
    }

    public function activity(Request $request): JsonResponse
    {
        $category = $request->query('category');
        $page = max(1, (int) $request->query('page', 1));

        return $this->json('student_activity', 'feed', $this->achievements->activity(
            $this->learner($request),
            is_string($category) ? $category : null,
            $page,
        ));
    }
}
