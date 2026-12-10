<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\BadgeStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Badge;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\SchoolBadge;
use App\Notifications\BadgeDecisionNotification;
use App\Support\Audit;
use App\Support\SvgSanitizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * School portal · badges (/school/badges, and the teacher's upload).
 *
 * Two origins with different rights:
 * - platform (Kalemon's library, «بارق»): the school can only stop / resume it, for itself
 *   (school_badge_stops); never edit or delete it (403).
 * - school: added by the administration (approved at once) or uploaded by a teacher under the
 *   school's upload policy — none (403), with_approval (pending, hidden from students), free.
 *
 * Stopping a badge only prevents awarding it again: students who earned it keep it.
 * Changing the policy to `free` leaves pending uploads pending (they still need a decision).
 */
class ManageSchoolBadges
{
    public const POLICIES = ['none', 'with_approval', 'free'];

    public const MAX_IMAGE_KB = 500;

    /**
     * The library (approved school badges + platform badges), with how often each was awarded in
     * this school.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function library(Institution $school): Collection
    {
        $stopped = DB::table('school_badge_stops')->where('institution_id', $school->id)->pluck('badge_id')->all();
        $platformAwards = DB::table('badge_awards')->join('learners', 'learners.id', '=', 'badge_awards.learner_id')
            ->where('learners.institution_id', $school->id)->whereNotNull('badge_awards.badge_id')
            ->groupBy('badge_awards.badge_id')->pluck(DB::raw('count(*)'), 'badge_awards.badge_id');

        $platform = Badge::query()->where('status', BadgeStatus::Active)->orderBy('name_ar')->get()
            ->map(fn (Badge $b): array => self::platformRow($b, in_array($b->id, $stopped, false), (int) ($platformAwards[$b->id] ?? 0)));

        $own = SchoolBadge::query()->where('institution_id', $school->id)->where('approval_status', SchoolBadge::APPROVED)
            ->with('uploader.user:id,name')->withCount('awards')->orderBy('name')->get()
            ->map(fn (SchoolBadge $b): array => self::schoolRow($b));

        return $own->concat($platform)->values();
    }

    /**
     * Teachers' uploads waiting for a decision.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function pending(Institution $school): Collection
    {
        return SchoolBadge::query()->where('institution_id', $school->id)->where('approval_status', SchoolBadge::PENDING)
            ->with('uploader.user:id,name')->withCount('awards')->oldest()->get()
            ->map(fn (SchoolBadge $b): array => self::schoolRow($b));
    }

    /**
     * Resolves "p12" (platform) or "s5" (school) to the badge.
     */
    public function find(Institution $school, string $key): Badge|SchoolBadge
    {
        $id = (int) substr($key, 1);

        $badge = match ($key[0] ?? '') {
            'p' => Badge::query()->where('status', BadgeStatus::Active)->find($id),
            's' => SchoolBadge::query()->where('institution_id', $school->id)->find($id),
            default => null,
        };

        return $badge ?? throw BusinessRuleException::make('NOT_FOUND', 404);
    }

    /**
     * Stores an uploaded image (PNG, or SVG after strict cleaning) and returns its public URL.
     */
    public function storeImage(UploadedFile $file, Institution $school): string
    {
        $disk = config('kalemon.media.disk');
        $isSvg = strtolower($file->getClientOriginalExtension()) === 'svg' || str_contains((string) $file->getMimeType(), 'svg');
        $path = 'school-badges/'.$school->id.'/'.Str::uuid().($isSvg ? '.svg' : '.png');

        if ($isSvg) {
            $clean = SvgSanitizer::clean((string) file_get_contents($file->getRealPath()));
            if ($clean === null) {
                throw BusinessRuleException::make('BADGE_IMAGE_UNSAFE', 422);
            }
            Storage::disk($disk)->put($path, $clean, ['visibility' => 'public', 'ContentType' => 'image/svg+xml']);
        } else {
            $info = @getimagesize($file->getRealPath());
            if ($info === false || ($info[2] ?? null) !== IMAGETYPE_PNG) {
                throw BusinessRuleException::make('BADGE_IMAGE_UNSAFE', 422);
            }
            Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'public']);
        }

        return Storage::disk($disk)->url($path);
    }

    /**
     * Added by the administration: approved at once.
     *
     * @param  array<string, mixed>  $data  name, criteria, color, image_url
     */
    public function create(Institution $school, array $data): SchoolBadge
    {
        return DB::transaction(function () use ($school, $data): SchoolBadge {
            $badge = SchoolBadge::query()->create([
                ...$data,
                'institution_id' => $school->id,
                'status' => SchoolBadge::AVAILABLE,
                'approval_status' => SchoolBadge::APPROVED,
                'created_by' => request()->user()?->getKey(),
                'decided_by' => request()->user()?->getKey(),
                'decided_at' => now(),
            ]);
            Audit::record('school.badge_created', AuditCategory::Content, $badge, $badge->name, $data, $school->id);

            return $badge;
        });
    }

    /**
     * A teacher's upload, under the school's policy.
     *
     * @param  array<string, mixed>  $data
     */
    public function upload(Institution $school, InstitutionMember $teacher, array $data): SchoolBadge
    {
        $policy = $school->badge_upload_policy;
        if ($policy === 'none') {
            throw BusinessRuleException::make('BADGE_UPLOAD_DISABLED', 403);
        }

        return DB::transaction(function () use ($school, $teacher, $data, $policy): SchoolBadge {
            $free = $policy === 'free';
            $badge = SchoolBadge::query()->create([
                ...$data,
                'institution_id' => $school->id,
                'status' => SchoolBadge::AVAILABLE,
                'approval_status' => $free ? SchoolBadge::APPROVED : SchoolBadge::PENDING,
                'uploaded_by_member_id' => $teacher->id,
                'no_real_faces_pledge' => true,
                'created_by' => $teacher->user_id,
                'decided_at' => $free ? now() : null,
            ]);
            Audit::record('school.badge_uploaded', AuditCategory::Content, $badge, $badge->name, ['policy' => $policy], $school->id);

            return $badge;
        });
    }

    /**
     * Edit a school badge. A teacher editing their own upload sends it back for approval (unless
     * the policy is `free`), which is also how a rejected badge is resubmitted.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Institution $school, SchoolBadge $badge, array $data, ?InstitutionMember $teacher = null): SchoolBadge
    {
        if ($teacher !== null) {
            if ($badge->uploaded_by_member_id !== $teacher->id) {
                throw BusinessRuleException::make('FORBIDDEN', 403);
            }
            if ($school->badge_upload_policy === 'none') {
                throw BusinessRuleException::make('BADGE_UPLOAD_DISABLED', 403);
            }
            $free = $school->badge_upload_policy === 'free';
            $data += [
                'approval_status' => $free ? SchoolBadge::APPROVED : SchoolBadge::PENDING,
                'rejection_note' => null,
                'decided_at' => $free ? now() : null,
                'decided_by' => null,
            ];
        }

        return DB::transaction(function () use ($school, $badge, $data): SchoolBadge {
            $before = $badge->only(['name', 'criteria', 'color', 'image_url', 'approval_status']);
            $badge->update($data);
            Audit::record('school.badge_updated', AuditCategory::Content, $badge, $badge->name, ['before' => $before, 'after' => $badge->only(array_keys($before))], $school->id);

            return $badge;
        });
    }

    public function stop(Institution $school, Badge|SchoolBadge $badge): void
    {
        DB::transaction(function () use ($school, $badge): void {
            if ($badge instanceof Badge) {
                DB::table('school_badge_stops')->insertOrIgnore(['institution_id' => $school->id, 'badge_id' => $badge->id, 'stopped_by' => request()->user()?->getKey(), 'stopped_at' => now()]);
            } else {
                $this->ensureApproved($badge);
                $badge->update(['status' => SchoolBadge::STOPPED]);
            }
            Audit::record('school.badge_stopped', AuditCategory::Content, $badge, self::nameOf($badge), ['origin' => self::originOf($badge)], $school->id);
        });
    }

    public function resume(Institution $school, Badge|SchoolBadge $badge): void
    {
        DB::transaction(function () use ($school, $badge): void {
            if ($badge instanceof Badge) {
                DB::table('school_badge_stops')->where('institution_id', $school->id)->where('badge_id', $badge->id)->delete();
            } else {
                $this->ensureApproved($badge);
                $badge->update(['status' => SchoolBadge::AVAILABLE]);
            }
            Audit::record('school.badge_resumed', AuditCategory::Content, $badge, self::nameOf($badge), ['origin' => self::originOf($badge)], $school->id);
        });
    }

    public function approve(Institution $school, SchoolBadge $badge): SchoolBadge
    {
        $this->ensurePending($badge);

        DB::transaction(function () use ($school, $badge): void {
            $badge->update(['approval_status' => SchoolBadge::APPROVED, 'rejection_note' => null, 'decided_by' => request()->user()?->getKey(), 'decided_at' => now()]);
            Audit::record('school.badge_approved', AuditCategory::Content, $badge, $badge->name, [], $school->id);
        });
        $badge->uploader?->user?->notify(new BadgeDecisionNotification($badge, 'approved'));

        return $badge;
    }

    /**
     * Not a deletion: the badge stays `rejected` with the note, and the teacher can edit and resubmit.
     */
    public function reject(Institution $school, SchoolBadge $badge, string $note): SchoolBadge
    {
        $this->ensurePending($badge);

        DB::transaction(function () use ($school, $badge, $note): void {
            $badge->update(['approval_status' => SchoolBadge::REJECTED, 'rejection_note' => $note, 'decided_by' => request()->user()?->getKey(), 'decided_at' => now()]);
            Audit::record('school.badge_rejected', AuditCategory::Content, $badge, $badge->name, ['note' => $note], $school->id);
        });
        $badge->uploader?->user?->notify(new BadgeDecisionNotification($badge, 'rejected'));

        return $badge;
    }

    /**
     * Deletes a school badge nobody earned; otherwise BADGE_HAS_AWARDS (stop it instead).
     */
    public function delete(Institution $school, SchoolBadge $badge): void
    {
        $awarded = $badge->awards()->count();
        if ($awarded > 0) {
            throw BusinessRuleException::make('BADGE_HAS_AWARDS', 409, ['awarded_count' => $awarded, 'suggested_action' => 'stop'], ['count' => $awarded]);
        }

        DB::transaction(function () use ($school, $badge): void {
            Audit::record('school.badge_deleted', AuditCategory::Content, $badge, $badge->name, [], $school->id);
            $badge->delete();
        });
    }

    public function setPolicy(Institution $school, string $policy): void
    {
        $before = $school->badge_upload_policy;
        if ($before === $policy) {
            return;
        }

        DB::transaction(function () use ($school, $policy, $before): void {
            $school->update(['badge_upload_policy' => $policy]);
            Audit::record('school.badge_policy_changed', AuditCategory::Content, $school, $school->name, ['before' => $before, 'after' => $policy], $school->id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function schoolRow(SchoolBadge $b): array
    {
        return [
            'type' => 'badges',
            'id' => 's'.$b->id,
            'attributes' => [
                'origin' => 'school',
                'name' => $b->name,
                'criteria' => $b->criteria,
                'color' => $b->color,
                'image_url' => $b->image_url,
                'status' => $b->status,
                'approval_status' => $b->approval_status,
                'rejection_note' => $b->rejection_note,
                'awarded_count' => (int) ($b->awards_count ?? $b->awards()->count()),
                'uploaded_by' => $b->uploader === null ? null : ['id' => $b->uploader->id, 'name' => $b->uploader->user?->name],
                'created_at' => $b->created_at?->toIso8601String(),
                'can_edit' => true,
                'can_delete' => true,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function platformRow(Badge $b, bool $stopped, int $awarded): array
    {
        return [
            'type' => 'badges',
            'id' => 'p'.$b->id,
            'attributes' => [
                'origin' => 'platform',
                'name' => $b->name_ar,
                'criteria' => $b->message_ar,
                'color' => null,
                'image_url' => $b->image_url,
                'status' => $stopped ? SchoolBadge::STOPPED : SchoolBadge::AVAILABLE,
                'approval_status' => SchoolBadge::APPROVED,
                'rejection_note' => null,
                'awarded_count' => $awarded,
                'uploaded_by' => null,
                'created_at' => $b->created_at?->toIso8601String(),
                'can_edit' => false,
                'can_delete' => false,
            ],
        ];
    }

    private function ensurePending(SchoolBadge $badge): void
    {
        if ($badge->approval_status !== SchoolBadge::PENDING) {
            throw BusinessRuleException::make('BADGE_NOT_PENDING', 409);
        }
    }

    private function ensureApproved(SchoolBadge $badge): void
    {
        if ($badge->approval_status !== SchoolBadge::APPROVED) {
            throw BusinessRuleException::make('BADGE_NOT_APPROVED', 409);
        }
    }

    private static function nameOf(Model $badge): string
    {
        return $badge instanceof Badge ? $badge->name_ar : $badge->name;
    }

    private static function originOf(Model $badge): string
    {
        return $badge instanceof Badge ? 'platform' : 'school';
    }
}
