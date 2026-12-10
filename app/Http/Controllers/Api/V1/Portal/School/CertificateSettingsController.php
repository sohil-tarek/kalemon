<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageCertificates;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Services\Portal\SchoolContext;
use App\Support\CertificateTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Certificates settings of the school: which types are on, who issues by hand, the template.
 * All audited. A template change only affects certificates issued afterwards.
 */
class CertificateSettingsController extends Controller
{
    public function __construct(private ManageCertificates $certificates) {}

    public function types(): JsonResponse
    {
        return $this->json($this->certificates->types($this->context()->school()));
    }

    /**
     * [{type, enabled}, …]
     */
    public function updateTypes(Request $request): JsonResponse
    {
        $request->validate([
            'types' => ['required', 'array', 'min:1'],
            'types.*.type' => ['required', Rule::in(Certificate::TYPES)],
            'types.*.enabled' => ['required', 'boolean'],
        ]);
        $this->certificates->setTypes($this->context()->school(), collect($request->input('types'))->mapWithKeys(fn (array $t): array => [$t['type'] => (bool) $t['enabled']])->all());

        return $this->types();
    }

    public function policy(): JsonResponse
    {
        return $this->policyResponse();
    }

    public function updatePolicy(Request $request): JsonResponse
    {
        $request->validate(['issue_by' => ['required', Rule::in(ManageCertificates::POLICIES)]]);
        $this->certificates->setPolicy($this->context()->school(), (string) $request->input('issue_by'));

        return $this->policyResponse();
    }

    public function template(): JsonResponse
    {
        return $this->templateResponse();
    }

    public function updateTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'color_scheme' => ['sometimes', Rule::in(CertificateTemplate::SCHEMES)],
            'school_display_name' => ['sometimes', 'string', 'min:2', 'max:150'],
            'signatory_1' => ['sometimes', 'array'],
            'signatory_1.title' => ['required_with:signatory_1', 'string', 'max:60'],
            'signatory_1.name' => ['nullable', 'string', 'max:100'],
            'signatory_1.source' => ['sometimes', Rule::in(['custom', 'group_teacher'])],
            'signatory_2' => ['sometimes', 'array'],
            'signatory_2.title' => ['required_with:signatory_2', 'string', 'max:60'],
            'signatory_2.name' => ['nullable', 'string', 'max:100'],
            'signatory_2.source' => ['sometimes', Rule::in(['custom', 'group_teacher'])],
        ], [], __('school_badges.template_attributes'));
        $this->certificates->setTemplate($this->context()->school(), $data);

        return $this->templateResponse();
    }

    private function policyResponse(): JsonResponse
    {
        return $this->json(['type' => 'certificate-policy', 'id' => (string) $this->context()->schoolId(), 'attributes' => [
            'issue_by' => $this->context()->school()->certificate_issue_policy,
            'options' => array_map(fn (string $p): array => ['value' => $p, 'label' => __('school_badges.issue_policies.'.$p)], ManageCertificates::POLICIES),
        ]]);
    }

    private function templateResponse(): JsonResponse
    {
        return $this->json(['type' => 'certificate-template', 'id' => (string) $this->context()->schoolId(), 'attributes' => [
            ...CertificateTemplate::of($this->context()->school()->refresh()),
            'color_schemes' => array_map(fn (string $s): array => ['value' => $s, 'label' => __('school_badges.color_schemes.'.$s), 'colors' => CertificateTemplate::PALETTES[$s]], CertificateTemplate::SCHEMES),
        ]]);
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
