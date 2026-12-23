<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Models\Division;
use App\Models\Learner;
use App\Models\LearnerReviewCard;
use App\Models\VocabularyItem;

/**
 * Daily vocabulary review. The server owns the spacing; the client only reports known / not known.
 */
class StudentReview
{
    public function __construct(private StudentDashboard $dashboard) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function due(Learner $learner): array
    {
        $this->ensureCards($learner);

        return LearnerReviewCard::query()
            ->where('learner_id', $learner->id)
            ->where('due_at', '<=', now())
            ->with(['word.audio', 'word.image'])
            ->orderBy('due_at')
            ->get()
            ->map(fn (LearnerReviewCard $card): array => $this->card($card))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function answer(Learner $learner, string $wordId, bool $known): array
    {
        $this->ensureCards($learner);
        $card = LearnerReviewCard::query()
            ->where('learner_id', $learner->id)
            ->where('vocabulary_item_id', (int) $wordId)
            ->first();
        abort_if($card === null, 404);

        $interval = $known ? min(30, max(1, $card->interval_days) * 2) : 1;
        $card->update([
            'interval_days' => $interval,
            'known_count' => $known ? $card->known_count + 1 : $card->known_count,
            'due_at' => now()->addDays($interval)->startOfDay(),
            'reviewed_at' => now(),
        ]);

        return [
            'word_id' => (int) $wordId,
            'known' => $known,
            'due_at' => $card->due_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(Learner $learner): array
    {
        $reviewed = LearnerReviewCard::query()
            ->where('learner_id', $learner->id)
            ->whereDate('reviewed_at', now()->toDateString())
            ->count();
        $known = LearnerReviewCard::query()
            ->where('learner_id', $learner->id)
            ->whereDate('reviewed_at', now()->toDateString())
            ->where('known_count', '>', 0)
            ->count();

        $stars = $reviewed > 0 ? 1 : 0;
        if ($stars > 0) {
            $learner->increment('stars');
        }

        return [
            'reviewed' => $reviewed,
            'known' => $known,
            'stars_awarded' => $stars,
        ];
    }

    private function ensureCards(Learner $learner): void
    {
        $course = $this->dashboard->activeCourse($learner);
        if ($course === null || $course->published_version_id === null) {
            return;
        }

        $divisionIds = Division::query()
            ->where('course_version_id', $course->published_version_id)
            ->pluck('id');

        VocabularyItem::query()
            ->where('course_version_id', $course->published_version_id)
            ->where('status', ContentStatus::Published)
            ->whereIn('division_id', $divisionIds)
            ->get()
            ->each(function (VocabularyItem $word) use ($learner): void {
                LearnerReviewCard::query()->firstOrCreate(
                    [
                        'learner_id' => $learner->id,
                        'vocabulary_item_id' => $word->id,
                    ],
                    [
                        'interval_days' => 1,
                        'known_count' => 0,
                        'due_at' => now(),
                    ],
                );
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function card(LearnerReviewCard $card): array
    {
        $word = $card->word;

        return [
            'word_id' => $word?->id,
            'word' => $word?->word_vocalized ?: $word?->word,
            'plain' => $word?->word,
            'audio_url' => $word?->audio?->external_url,
            'image_url' => $word?->image?->external_url,
            'due_at' => $card->due_at->toIso8601String(),
        ];
    }
}
