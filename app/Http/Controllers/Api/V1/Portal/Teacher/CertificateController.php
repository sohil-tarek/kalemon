<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Actions\School\ManageCertificates;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Learner;
use App\Services\Portal\SchoolContext;
use App\Support\CertificatePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Teacher portal · certificates: what they issued (with the school's decision) and issuing an
 * excellence certificate to a student of their groups, per the school's policy.
 */
class CertificateController extends Controller
{
    public function __construct(private ManageCertificates $certificates) {}

    public function index(Request $request): JsonResponse
    {
        $rows = Certificate::query()->where('institution_id', $this->context()->schoolId())->where('issued_by', $request->user()->id)
            ->latest()->limit(200)->get();

        return new JsonResponse([
            'data' => $rows->map(fn (Certificate $c): array => CertificatePresenter::row($c))->all(),
            'meta' => ['issue_policy' => $this->context()->school()->certificate_issue_policy],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function store(Request $request): JsonResponse
    {
        $school = $this->context()->school();
        $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('learners', 'id')->where('institution_id', $school->id)],
            'reason' => ['required', 'string', 'min:3', 'max:480'],
        ], [], ['student_id' => __('school_badges.attributes.student'), 'reason' => __('school_badges.attributes.excellence_reason')]);

        $certificate = $this->certificates->issueExcellence($school, Learner::query()->findOrFail($request->integer('student_id')), (string) $request->input('reason'), $request->user(), $this->context()->member);

        return new JsonResponse(['data' => CertificatePresenter::row($certificate, true)], 201, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
