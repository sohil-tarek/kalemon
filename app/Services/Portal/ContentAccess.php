<?php

namespace App\Services\Portal;

use App\Models\Exam;
use App\Models\LessonElement;
use Illuminate\Support\Collection;

/**
 * What one student may open in one course right now (worked out by StudentAccess).
 */
readonly class ContentAccess
{
    /**
     * @param  bool  $sequential  self / hybrid: an open lesson opens all its elements
     * @param  array<string, true>  $divisions  open division uids
     * @param  array<string, true>  $units  open unit uids
     * @param  array<string, true>  $lessons  open lesson uids
     * @param  array<string, true>  $elements  class mode: open element uids
     * @param  array<int, true>  $exams  open exam ids
     * @param  Collection<int, Exam>  $publishedExams  the course's published exams
     */
    public function __construct(
        public bool $sequential,
        public array $divisions,
        public array $units,
        public array $lessons,
        public array $elements,
        public array $exams,
        public Collection $publishedExams,
        public ?string $currentDivisionUid,
        public ?string $currentUnitUid,
        public ?string $currentLessonUid,
    ) {}

    public function divisionOpen(string $uid): bool
    {
        return isset($this->divisions[$uid]);
    }

    public function unitOpen(string $uid): bool
    {
        return isset($this->units[$uid]);
    }

    public function lessonOpen(string $uid): bool
    {
        return isset($this->lessons[$uid]);
    }

    public function elementOpen(LessonElement $element): bool
    {
        return $this->sequential ? $this->lessonOpen((string) $element->lesson?->uid) : isset($this->elements[$element->uid]);
    }

    public function examOpen(int $id): bool
    {
        return isset($this->exams[$id]);
    }

    /**
     * How often the student may take an exam. Only class mode has a limit: in self / hybrid the
     * student has to pass to go on, so they may try again without end (null).
     */
    public function maxAttempts(?int $examLimit): ?int
    {
        return $this->sequential ? null : $examLimit;
    }
}
