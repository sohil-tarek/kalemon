<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Actions\School\ManageCertificates;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Learner;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\TeacherScope;
use App\Support\CertificatePresenter;
use App\Support\CertificateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Teacher portal · certificates: what they issued (with the school's decision) and issuing an
 * excellence certificate to a student of their groups, per the school's policy.
 */
class CertificateController extends Controller
{
    public function __construct(private ManageCertificates $certificates) {}

    public function index(Request $request): JsonResponse
    {
        $studentIds = DB::table('learner_group_learner')
            ->whereIn('learner_group_id', app(TeacherScope::class)->groups()->select('learner_groups.id'))
            ->pluck('learner_id');
        $rows = Certificate::query()->where('institution_id', $this->context()->schoolId())
            ->where(function ($query) use ($request, $studentIds): void {
                $query->where('issued_by', $request->user()->id)->orWhereIn('learner_id', $studentIds);
            })
            ->with('issuer:id,name')->latest()->limit(200)->get();

        return new JsonResponse([
            'data' => $rows->map(fn (Certificate $c): array => CertificatePresenter::row($c, true))->all(),
            'meta' => ['issue_policy' => $this->context()->school()->certificate_issue_policy],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(string $certificate): JsonResponse
    {
        return new JsonResponse([
            'data' => CertificatePresenter::row($this->find($certificate), true),
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function download(string $certificate, CertificateRenderer $renderer): Response
    {
        $found = $this->find($certificate);
        $content = $renderer->pdf($found);
        $this->certificates->downloaded($found, request()->user(), 'teacher');

        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.CertificateRenderer::filename($found).'"']);
    }

    public function preview(string $certificate, CertificateRenderer $renderer): Response
    {
        return response($renderer->html($this->find($certificate)), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function revoke(Request $request, string $certificate): JsonResponse
    {
        $found = $this->find($certificate);
        if ((int) $found->issued_by !== (int) $request->user()->id) {
            throw BusinessRuleException::make('FORBIDDEN', 403);
        }
        $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return new JsonResponse([
            'data' => CertificatePresenter::row($this->certificates->revoke($this->context()->school(), $found, (string) $request->input('reason')), true),
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function sendGuardian(string $certificate): JsonResponse
    {
        $found = $this->find($certificate);
        $learner = $found->learner()->with(['guardian', 'guardianLinks.guardian'])->first();
        $guardian = $learner?->guardian ?? $learner?->guardianLinks->first()?->guardian;
        if ($guardian === null) {
            throw BusinessRuleException::make('NO_GUARDIAN_LINKED', 422);
        }

        $guardian->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'certificate',
            'data' => ['type' => 'certificate', 'title' => $found->title, 'body' => $found->student_name, 'link' => '/guardian/certificates'],
        ]);

        return new JsonResponse(['data' => CertificatePresenter::row($found, true), 'meta' => ['guardian' => $guardian->name]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function find(string $id): Certificate
    {
        $studentIds = DB::table('learner_group_learner')
            ->whereIn('learner_group_id', app(TeacherScope::class)->groups()->select('learner_groups.id'))
            ->pluck('learner_id');

        return Certificate::query()->where('institution_id', $this->context()->schoolId())
            ->where(function ($query) use ($studentIds): void {
                $query->whereIn('learner_id', $studentIds)->orWhere('issued_by', request()->user()->id);
            })
            ->with('issuer:id,name')
            ->findOrFail((int) $id);
    }

    public function store(Request $request): JsonResponse
    {
        $school = $this->context()->school();
        $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('learners', 'id')->where('institution_id', $school->id)],
            'reason' => ['required', 'string', 'min:3', 'max:480'],
        ], [], ['student_id' => __('school_badges.attributes.student'), 'reason' => __('school_badges.attributes.excellence_reason')]);

        $certificate = $this->certificates->issueExcellence($school, Learner::query()->findOrFail($request->integer('student_id')), (string) $request->input('reason'), $request->user(), $this->context()->member);

        return new JsonResponse(['data' => CertificatePresenter::row($certificate->load('issuer:id,name'), true)], 201, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
