<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Actions\School\ManageSchoolBadges;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Portal\School\BadgeController as SchoolBadgeController;
use App\Http\Controllers\Controller;
use App\Models\SchoolBadge;
use App\Services\Portal\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Teacher portal · badges: the badges they can award, their own uploads (with the school's
 * decision), and uploading under the school's policy (none → 403 BADGE_UPLOAD_DISABLED).
 */
class BadgeController extends Controller
{
    public function __construct(private ManageSchoolBadges $badges) {}

    public function index(Request $request): JsonResponse
    {
        $context = $this->context();
        $mine = SchoolBadge::query()->where('institution_id', $context->schoolId())->where('uploaded_by_member_id', $context->member->id)
            ->with('uploader.user:id,name')->withCount('awards')->latest()->get()
            ->map(fn (SchoolBadge $b): array => ManageSchoolBadges::schoolRow($b));

        $library = $this->badges->library($context->school())->where('attributes.status', SchoolBadge::AVAILABLE)->values();
        $source = $request->query('source');
        if ($source === 'bareq') {
            $library = $library->where('attributes.origin', 'platform')->values();
        } elseif ($source === 'school') {
            $library = $library->where('attributes.origin', 'school')->values();
        } elseif ($source === 'mine') {
            $library = collect($mine)->values();
        }

        return new JsonResponse([
            'data' => $library->all(),
            'meta' => [
                'my_uploads' => $mine->all(),
                'upload_policy' => $context->school()->badge_upload_policy,
            ],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(string $badge): JsonResponse
    {
        $found = $this->badges->find($this->context()->school(), $badge);
        if ($found instanceof SchoolBadge) {
            $found->load('uploader.user')->loadCount('awards');

            return new JsonResponse(['data' => ManageSchoolBadges::schoolRow($found)], 200, ['Content-Type' => 'application/vnd.api+json']);
        }

        $stopped = $this->badges->library($this->context()->school())
            ->first(fn (array $row): bool => $row['id'] === 'p'.$found->id);

        return new JsonResponse(['data' => $stopped ?? ManageSchoolBadges::platformRow($found, false, 0)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        $this->ensureUploadsAllowed();
        $request->validate(SchoolBadgeController::imageRules(), SchoolBadgeController::imageMessages());

        return new JsonResponse(['data' => ['image_url' => $this->badges->storeImage($request->file('file'), $this->context()->school())]], 201);
    }

    /**
     * { name, criteria, color, image_url, no_real_faces_pledge: true } — «بلا وجوه أشخاص حقيقيين»
     * can't be checked by a machine: the teacher pledges it and the reviewer checks it.
     */
    public function store(Request $request): JsonResponse
    {
        $this->ensureUploadsAllowed();
        $data = $request->validate([
            ...SchoolBadgeController::rules($this->context()->schoolId(), true),
            'no_real_faces_pledge' => ['accepted'],
        ], [], ['no_real_faces_pledge' => __('school_badges.attributes.pledge')]);
        unset($data['no_real_faces_pledge']);

        $badge = $this->badges->upload($this->context()->school(), $this->context()->member, $data);

        return new JsonResponse(['data' => ManageSchoolBadges::schoolRow($badge->load('uploader.user'))], 201, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Edit an own upload (also how a rejected one is resubmitted).
     */
    public function update(Request $request, string $badge): JsonResponse
    {
        $context = $this->context();
        $found = $this->badges->find($context->school(), $badge);
        if (! $found instanceof SchoolBadge) {
            throw BusinessRuleException::make('PLATFORM_BADGE_READ_ONLY', 403);
        }
        $data = $request->validate(SchoolBadgeController::rules($context->schoolId(), false));

        return new JsonResponse(['data' => ManageSchoolBadges::schoolRow($this->badges->update($context->school(), $found, $data, $context->member)->load('uploader.user'))], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function policy(): JsonResponse
    {
        $policy = $this->context()->school()->badge_upload_policy;

        return new JsonResponse(['data' => [
            'type' => 'teacher-badge-policy',
            'id' => (string) $this->context()->schoolId(),
            'attributes' => [
                'upload_policy' => $policy,
                'requires_approval' => $policy === 'with_approval',
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function destroy(string $badge): JsonResponse
    {
        $found = $this->ownBadge($badge);
        $this->badges->delete($this->context()->school(), $found);

        return new JsonResponse(null, 204);
    }

    public function stop(string $badge): JsonResponse
    {
        $found = $this->ownBadge($badge);
        $this->badges->stop($this->context()->school(), $found);

        return new JsonResponse(['data' => ManageSchoolBadges::schoolRow($found->fresh())], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function resume(string $badge): JsonResponse
    {
        $found = $this->ownBadge($badge);
        $this->badges->resume($this->context()->school(), $found);

        return new JsonResponse(['data' => ManageSchoolBadges::schoolRow($found->fresh())], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function requestApproval(string $badge): JsonResponse
    {
        $found = $this->ownBadge($badge);
        $found->update(['approval_status' => SchoolBadge::PENDING, 'rejection_note' => null]);

        return new JsonResponse(['data' => ManageSchoolBadges::schoolRow($found->fresh())], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function ownBadge(string $badge): SchoolBadge
    {
        $found = $this->badges->find($this->context()->school(), $badge);
        if (! $found instanceof SchoolBadge || (int) $found->uploaded_by_member_id !== (int) $this->context()->member->id) {
            throw BusinessRuleException::make('PLATFORM_BADGE_READ_ONLY', 403);
        }

        return $found;
    }

    private function ensureUploadsAllowed(): void
    {
        if ($this->context()->school()->badge_upload_policy === 'none') {
            throw BusinessRuleException::make('BADGE_UPLOAD_DISABLED', 403);
        }
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
