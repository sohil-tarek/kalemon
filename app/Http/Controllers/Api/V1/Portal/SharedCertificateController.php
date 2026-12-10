<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Support\CertificatePresenter;
use App\Support\CertificateRenderer;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public share page of a certificate (no login): only what is printed on it. A revoked
 * certificate or a link turned off answers 404 CERTIFICATE_LINK_INVALID.
 */
class SharedCertificateController extends Controller
{
    public function show(string $token): JsonResponse
    {
        return new JsonResponse(['data' => CertificatePresenter::row($this->find($token), public: true)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function document(string $token, CertificateRenderer $renderer): Response
    {
        return response($renderer->html($this->find($token)), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Robots-Tag' => 'noindex']);
    }

    public function pdf(string $token, CertificateRenderer $renderer): Response
    {
        $found = $this->find($token);

        return response($renderer->pdf($found), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.CertificateRenderer::filename($found).'"', 'X-Robots-Tag' => 'noindex']);
    }

    private function find(string $token): Certificate
    {
        $certificate = strlen($token) === 48 ? Certificate::query()->issued()->where('share_token', $token)->first() : null;

        return $certificate ?? throw BusinessRuleException::make('CERTIFICATE_LINK_INVALID', 404);
    }
}
