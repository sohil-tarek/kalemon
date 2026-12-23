<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Models\Course;
use App\Models\Learner;
use App\Models\LearnerElementProgress;
use App\Models\Lesson;
use App\Models\LessonElement;

/**
 * Lessons and elements the logged-in student may open.
 */
class StudentLessons
{
    public function __construct(
        private StudentCourses $courses,
        private LessonContent $content,
    ) {}

    public function lesson(Learner $learner, string $courseKey, string $lessonKey): Lesson
    {
        $course = $this->courses->course($learner, $courseKey);
        $lesson = $this->findLesson($course, $lessonKey);

        abort_if($lesson === null || ! $this->isOpen($learner, $course, $lesson), 404);

        return $lesson;
    }

    /**
     * A teacher-assigned lesson stays open even when the course tree still locks it.
     */
    public function assignedLesson(Learner $learner, Course $course, string $lessonKey): Lesson
    {
        $allowed = $this->courses->courses($learner)->contains(fn (Course $row): bool => $row->id === $course->id);
        $lesson = $this->findLesson($course, $lessonKey);

        abort_if(! $allowed || $lesson === null || $lesson->status === ContentStatus::Archived, 404);

        return $lesson;
    }

    public function lessonByKey(Learner $learner, string $lessonKey): Lesson
    {
        foreach ($this->courses->courses($learner) as $course) {
            $lesson = $this->findLesson($course, $lessonKey);

            if ($lesson !== null && $this->isOpen($learner, $course, $lesson)) {
                return $lesson;
            }
        }

        abort(404);
    }

    public function elementInLesson(Learner $learner, string $lessonKey, string $elementKey): LessonElement
    {
        $lesson = $this->lessonByKey($learner, $lessonKey);
        $element = $this->element($learner, $elementKey);

        abort_if($element->lesson_id !== $lesson->id, 404);

        return $element;
    }

    public function courseForLesson(Lesson $lesson): Course
    {
        $course = Course::query()
            ->where('published_version_id', $lesson->course_version_id)
            ->first();

        abort_if($course === null, 404);

        return $course;
    }

    public function element(Learner $learner, string $elementKey): LessonElement
    {
        $element = LessonElement::query()
            ->where('status', '!=', ContentStatus::Archived)
            ->where(function ($query) use ($elementKey): void {
                $query->where('uid', $elementKey);

                if (ctype_digit($elementKey)) {
                    $query->orWhere('id', (int) $elementKey);
                }
            })
            ->with(['lesson.unit.division', 'contentType.fields'])
            ->first();

        abort_if($element === null || $element->lesson === null, 404);

        $course = Course::query()
            ->where('published_version_id', $element->course_version_id)
            ->first();

        abort_if($course === null, 404);

        $allowed = $this->courses->courses($learner)->contains(fn (Course $row): bool => $row->id === $course->id);
        abort_if(! $allowed || ! $this->isOpen($learner, $course, $element->lesson), 404);

        return $element;
    }

    /**
     * A teacher-assigned element stays open even when the course tree still locks its lesson.
     */
    public function assignedElement(Learner $learner, string $elementKey): LessonElement
    {
        $element = LessonElement::query()
            ->where('status', '!=', ContentStatus::Archived)
            ->where(function ($query) use ($elementKey): void {
                $query->where('uid', $elementKey);

                if (ctype_digit($elementKey)) {
                    $query->orWhere('id', (int) $elementKey);
                }
            })
            ->with(['lesson.unit.division', 'contentType.fields'])
            ->first();

        abort_if($element === null || $element->lesson === null, 404);

        $course = Course::query()
            ->where('published_version_id', $element->course_version_id)
            ->first();

        abort_if($course === null, 404);

        $allowed = $this->courses->courses($learner)->contains(fn (Course $row): bool => $row->id === $course->id);
        abort_if(! $allowed || $element->lesson->status === ContentStatus::Archived, 404);

        return $element;
    }

    /**
     * @return array<string, mixed>
     */
    public function lessonPayload(Lesson $lesson, Learner $learner): array
    {
        $payload = $this->content->lesson($lesson);
        $done = LearnerElementProgress::query()
            ->where('learner_id', $learner->id)
            ->where('lesson_uid', $lesson->uid)
            ->pluck('element_uid')
            ->all();

        $payload['elements'] = collect($payload['elements'])
            ->map(function (array $element) use ($done): array {
                $element['completed'] = in_array($element['uid'], $done, true);

                return $element;
            })
            ->values()
            ->all();

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function elementPayload(LessonElement $element): array
    {
        return $this->content->element($element);
    }

    private function findLesson(Course $course, string $lessonKey): ?Lesson
    {
        if ($course->published_version_id === null) {
            return null;
        }

        return Lesson::query()
            ->where('course_version_id', $course->published_version_id)
            ->where('status', '!=', ContentStatus::Archived)
            ->where(function ($query) use ($lessonKey): void {
                $query->where('uid', $lessonKey)
                    ->orWhere('code', $lessonKey);

                if (ctype_digit($lessonKey)) {
                    $query->orWhere('id', (int) $lessonKey);
                }
            })
            ->first();
    }

    private function isOpen(Learner $learner, Course $course, Lesson $lesson): bool
    {
        if ($lesson->status === ContentStatus::Archived) {
            return false;
        }

        $lesson->loadMissing(['unit.division']);
        $tree = $this->courses->tree($learner, $course);

        foreach ($tree['divisions'] as $division) {
            foreach ($division['units'] as $unit) {
                foreach ($unit['lessons'] as $row) {
                    if ($row['uid'] === $lesson->uid) {
                        return $row['locked'] === false;
                    }
                }
            }
        }

        return false;
    }
}
