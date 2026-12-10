<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageSchoolBadges;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\SchoolBadge;
use App\Services\Portal\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * School portal · badges tab (/school/badges). Badge ids are "s<id>" (the school's own) or
 * "p<id>" (Kalemon's platform badges, which the school can only stop / resume).
 */
class BadgeController extends Controller
{
    public function __construct(private ManageSchoolBadges $badges) {}

    /**
     * Header chips and the sidebar count (pending badges + pending certificates).
     */
    public function summary(): JsonResponse
    {
        $school = $this->context()->school();
        $pendingBadges = SchoolBadge::query()->where('institution_id', $school->id)->where('approval_status', SchoolBadge::PENDING)->count();
        $pendingCertificates = Certificate::query()->where('institution_id', $school->id)->where('approval_status', 'pending')->count();

        return $this->json(['type' => 'badges-summary', 'id' => (string) $school->id, 'attributes' => [
            'certificates_last_30_days' => Certificate::query()->where('institution_id', $school->id)->issued()->where('issued_at', '>=', now()->subDays(30)->startOfDay())->count(),
            'pending_badges' => $pendingBadges,
            'pending_certificates' => $pendingCertificates,
            'pending_total' => $pendingBadges + $pendingCertificates,
            'available_badges' => $this->badges->library($school)->where('attributes.status', SchoolBadge::AVAILABLE)->count(),
        ]]);
    }

    /**
     * The library. filter[status]: all (default) | available | stopped; filter[search]: name;
     * filter[origin]: platform | school.
     */
    public function index(Request $request): JsonResponse
    {
        $all = $this->badges->library($this->context()->school());
        $filters = (array) $request->query('filter', []);
        $search = trim((string) ($filters['search'] ?? ''));
        $rows = $all
            ->when(in_array($filters['status'] ?? 'all', [SchoolBadge::AVAILABLE, SchoolBadge::STOPPED], true), fn ($c) => $c->where('attributes.status', $filters['status']))
            ->when(in_array($filters['origin'] ?? null, ['platform', 'school'], true), fn ($c) => $c->where('attributes.origin', $filters['origin']))
            ->when($search !== '', fn ($c) => $c->filter(fn (array $b): bool => mb_stripos($b['attributes']['name'], $search) !== false))
            ->values();

        return $this->json($rows->all(), ['counts' => [
            'all' => $all->count(),
            'available' => $all->where('attributes.status', SchoolBadge::AVAILABLE)->count(),
            'stopped' => $all->where('attributes.status', SchoolBadge::STOPPED)->count(),
        ]]);
    }

    public function pending(): JsonResponse
    {
        $rows = $this->badges->pending($this->context()->school());

        return $this->json($rows->all(), ['count' => $rows->count()]);
    }

    /**
     * multipart `file`: PNG or SVG up to 500 KB. SVGs are cleaned (scripts, handlers and outside
     * links removed; unknown elements refused).
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate(self::imageRules(), self::imageMessages());

        return new JsonResponse(['data' => ['image_url' => $this->badges->storeImage($request->file('file'), $this->context()->school())]], 201);
    }

    public function store(Request $request): JsonResponse
    {
        $badge = $this->badges->create($this->context()->school(), $request->validate(self::rules($this->context()->schoolId(), true)));

        return $this->json(ManageSchoolBadges::schoolRow($badge->load('uploader.user')), [], 201);
    }

    public function update(Request $request, string $badge): JsonResponse
    {
        $found = $this->schoolBadge($badge);
        $updated = $this->badges->update($this->context()->school(), $found, $request->validate(self::rules($this->context()->schoolId(), false)));

        return $this->json(ManageSchoolBadges::schoolRow($updated->load('uploader.user')));
    }

    public function destroy(string $badge): Response
    {
        $this->badges->delete($this->context()->school(), $this->schoolBadge($badge));

        return response()->noContent();
    }

    public function stop(string $badge): JsonResponse
    {
        $school = $this->context()->school();
        $this->badges->stop($school, $this->badges->find($school, $badge));

        return $this->row($badge);
    }

    public function resume(string $badge): JsonResponse
    {
        $school = $this->context()->school();
        $this->badges->resume($school, $this->badges->find($school, $badge));

        return $this->row($badge);
    }

    public function approve(string $badge): JsonResponse
    {
        return $this->json(ManageSchoolBadges::schoolRow($this->badges->approve($this->context()->school(), $this->schoolBadge($badge))));
    }

    public function reject(Request $request, string $badge): JsonResponse
    {
        $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']], [], ['note' => __('school_badges.attributes.note')]);

        return $this->json(ManageSchoolBadges::schoolRow($this->badges->reject($this->context()->school(), $this->schoolBadge($badge), (string) $request->input('note'))));
    }

    public function policy(): JsonResponse
    {
        return $this->policyResponse();
    }

    public function updatePolicy(Request $request): JsonResponse
    {
        $request->validate(['teacher_upload' => ['required', Rule::in(ManageSchoolBadges::POLICIES)]]);
        $this->badges->setPolicy($this->context()->school(), (string) $request->input('teacher_upload'));

        return $this->policyResponse();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(int $schoolId, bool $creating): array
    {
        $prefix = Storage::disk(config('kalemon.media.disk'))->url('school-badges/'.$schoolId.'/');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:60'],
            'criteria' => ['sometimes', 'nullable', 'string', 'max:300'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:500', 'starts_with:'.$prefix],
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function imageRules(): array
    {
        return ['file' => ['required', 'file', 'max:'.ManageSchoolBadges::MAX_IMAGE_KB, 'mimes:png,svg']];
    }

    /**
     * @return array<string, string>
     */
    public static function imageMessages(): array
    {
        return ['file.mimes' => __('school_badges.image.format'), 'file.max' => __('school_badges.image.too_big')];
    }

    private function policyResponse(): JsonResponse
    {
        return $this->json(['type' => 'badge-policy', 'id' => (string) $this->context()->schoolId(), 'attributes' => [
            'teacher_upload' => $this->context()->school()->badge_upload_policy,
            'options' => array_map(fn (string $p): array => ['value' => $p, 'label' => __('school_badges.upload_policies.'.$p)], ManageSchoolBadges::POLICIES),
        ]]);
    }

    private function row(string $key): JsonResponse
    {
        $row = $this->badges->library($this->context()->school())->firstWhere('id', $key);

        return $this->json($row);
    }

    private function schoolBadge(string $key): SchoolBadge
    {
        $badge = $this->badges->find($this->context()->school(), $key);
        if (! $badge instanceof SchoolBadge) {
            throw BusinessRuleException::make('PLATFORM_BADGE_READ_ONLY', 403);
        }

        return $badge;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function json(mixed $data, ?array $meta = [], int $status = 200): JsonResponse
    {
        return new JsonResponse($meta ? ['data' => $data, 'meta' => $meta] : ['data' => $data], $status, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }
}
