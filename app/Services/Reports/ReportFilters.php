<?php

namespace App\Services\Reports;

use App\Enums\TeachingMode;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use Illuminate\Support\Carbon;

/**
 * The filters shared by every report (period, course, group, teacher, learning mode), the dates
 * they mean in the school's timezone, and the one-line label shown under the filters, in exports
 * and in scheduled emails («آخر 30 يوماً · المدرسة كاملة»).
 */
class ReportFilters
{
    public const PERIODS = ['last_7_days', 'last_30_days', 'this_term', 'this_year'];

    public function __construct(
        public readonly string $period = 'last_30_days',
        public readonly ?int $course = null,
        public readonly ?int $group = null,
        public readonly ?int $teacher = null,
        public readonly ?string $mode = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input  period, course, group, teacher, mode (`all` or empty = no filter)
     */
    public static function from(array $input): self
    {
        $id = fn (string $key): ?int => isset($input[$key]) && $input[$key] !== 'all' && $input[$key] !== '' ? (int) $input[$key] : null;
        $mode = $input['mode'] ?? null;

        return new self(
            in_array($input['period'] ?? null, self::PERIODS, true) ? $input['period'] : 'last_30_days',
            $id('course'),
            $id('group'),
            $id('teacher'),
            in_array($mode, ['class', 'hybrid', 'self'], true) ? $mode : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['period' => $this->period, 'course' => $this->course, 'group' => $this->group, 'teacher' => $this->teacher, 'mode' => $this->mode];
    }

    public function teachingMode(): ?TeachingMode
    {
        return $this->mode === null ? null : TeachingMode::fromPortal($this->mode);
    }

    /**
     * First and last day of the period (the last day is today), in the school's timezone.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function range(Institution $school): array
    {
        $today = Carbon::now($school->timezone ?: config('app.timezone'))->startOfDay();

        $from = match ($this->period) {
            'last_7_days' => $today->copy()->subDays(6),
            'this_term' => $today->month >= 9 ? $today->copy()->setDate($today->year, 9, 1)
                : ($today->month >= 2 ? $today->copy()->setDate($today->year, 2, 1) : $today->copy()->setDate($today->year - 1, 9, 1)),
            'this_year' => $today->month >= 9 ? $today->copy()->setDate($today->year, 9, 1) : $today->copy()->setDate($today->year - 1, 9, 1),
            default => $today->copy()->subDays(29),
        };

        return [$from, $today];
    }

    /**
     * The period just before, of the same length (for «الفترة السابقة»).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function previousRange(Institution $school): array
    {
        [$from, $to] = $this->range($school);
        $days = (int) $from->diffInDays($to) + 1;

        return [$from->copy()->subDays($days), $from->copy()->subDay()];
    }

    /**
     * «آخر 30 يوماً · المدرسة كاملة» / «هذا الفصل · نور · بارق L1-أ · مدمج».
     */
    public function label(Institution $school): string
    {
        $parts = [__('reports.periods.'.$this->period)];

        if ($this->course !== null) {
            $parts[] = Course::query()->whereKey($this->course)->value('name');
        }
        if ($this->group !== null) {
            $parts[] = LearnerGroup::query()->where('institution_id', $school->id)->whereKey($this->group)->value('name');
        }
        if ($this->teacher !== null) {
            $parts[] = InstitutionMember::query()->where('institution_id', $school->id)->whereKey($this->teacher)->with('user:id,name')->first()?->user?->name;
        }
        if ($this->mode !== null) {
            $parts[] = __('school.modes.'.$this->mode);
        }
        if (count($parts) === 1) {
            $parts[] = __('reports.whole_school');
        }

        return implode(' · ', array_filter($parts));
    }

    public function cacheKey(): string
    {
        return md5(json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }
}
