<?php

namespace App\Actions\Badges;

use App\Enums\AuditCategory;
use App\Enums\BadgeStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Badge;
use App\Support\Audit;
use App\Support\BadgeImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The badge library (مكتبة الشارات). Every write is audited with before / after values.
 */
class ManageBadges
{
    private const AUDITED = ['name_ar', 'name_en', 'message_ar', 'message_en', 'image_url', 'type', 'visibility', 'status'];

    /**
     * New badges start as drafts unless `status: active` is sent (and the badge is complete).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Badge
    {
        $badge = new Badge([
            ...$data,
            'status' => $data['status'] ?? BadgeStatus::Draft->value,
            'created_by' => request()->user()?->getKey(),
        ]);

        $this->ensureActivatable($badge);

        return DB::transaction(function () use ($badge): Badge {
            $badge->save();

            Audit::record('badge.created', AuditCategory::Content, $badge, $badge->name_ar, [
                'before' => null,
                'after' => $this->snapshot($badge),
            ]);

            return $badge->loadCount(['awards as awarded_count']);
        });
    }

    /**
     * Partial change. An active badge must stay complete (BADGE_NOT_READY).
     *
     * @param  array<string, mixed>  $changes
     */
    public function update(Badge $badge, array $changes): Badge
    {
        $before = $this->snapshot($badge);
        $badge->fill($changes);

        if (! $badge->isDirty()) {
            return $badge->loadCount(['awards as awarded_count']);
        }

        $this->ensureActivatable($badge);

        return DB::transaction(function () use ($badge, $before): Badge {
            $badge->save();
            $this->audit('badge.updated', $badge, $before);

            return $badge->loadCount(['awards as awarded_count']);
        });
    }

    /**
     * Draft / active / disabled. Disabling only stops new awards: earned badges are untouched.
     */
    public function changeStatus(Badge $badge, BadgeStatus $status): Badge
    {
        if ($badge->status === $status) {
            return $badge->loadCount(['awards as awarded_count']);
        }

        $before = $this->snapshot($badge);
        $badge->status = $status;
        $this->ensureActivatable($badge);

        return DB::transaction(function () use ($badge, $before): Badge {
            $badge->save();
            $this->audit('badge.status_changed', $badge, $before);

            return $badge->loadCount(['awards as awarded_count']);
        });
    }

    /**
     * Soft-deletes a badge nobody earned. Otherwise BADGE_HAS_AWARDS: disable it instead.
     */
    public function delete(Badge $badge): void
    {
        $awarded = $badge->awards()->count();

        if ($awarded > 0) {
            throw BusinessRuleException::make('BADGE_HAS_AWARDS', 409, [
                'awarded_count' => $awarded,
                'suggested_action' => 'disable',
            ], ['count' => $awarded]);
        }

        DB::transaction(function () use ($badge): void {
            Audit::record('badge.deleted', AuditCategory::Content, $badge, $badge->name_ar, [
                'before' => $this->snapshot($badge),
                'after' => null,
            ]);
            $badge->delete();
        });
    }

    /**
     * Stores a checked badge image (see BadgeImage) and returns its public URL.
     */
    public function storeImage(UploadedFile $file): string
    {
        $disk = config('kalemon.media.disk');
        $extension = BadgeImage::isSvg($file) ? 'svg' : 'png';
        $path = $file->storeAs('badges/'.now()->format('Y/m'), Str::uuid().'.'.$extension, ['disk' => $disk, 'visibility' => 'public']);

        return Storage::disk($disk)->url($path);
    }

    private function ensureActivatable(Badge $badge): void
    {
        if ($badge->status !== BadgeStatus::Active) {
            return;
        }

        $missing = $badge->missingForActivation();

        if ($missing !== []) {
            throw BusinessRuleException::make('BADGE_NOT_READY', 422, ['missing' => $missing]);
        }
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function audit(string $action, Badge $badge, array $before): void
    {
        $after = $this->snapshot($badge);
        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        Audit::record($action, AuditCategory::Content, $badge, $badge->name_ar, [
            'before' => array_intersect_key($before, array_flip($changed)),
            'after' => array_intersect_key($after, array_flip($changed)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Badge $badge): array
    {
        $values = [];

        foreach (self::AUDITED as $key) {
            $value = $badge->getAttribute($key);
            $values[$key] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $values;
    }
}
