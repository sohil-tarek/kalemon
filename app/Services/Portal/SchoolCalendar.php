<?php

namespace App\Services\Portal;

use App\Models\Institution;
use Illuminate\Support\Carbon;

/**
 * The academic calendar of a school: its terms (default: 1 Sep – 31 Jan and 1 Feb – 30 Jun),
 * holidays and weekly days off (default Friday and Saturday). All dates are in the school's
 * timezone.
 */
class SchoolCalendar
{
    public const DEFAULT_WEEKEND = [5, 6];

    /**
     * The terms of the school year that contains $day (saved ones, or the defaults).
     *
     * @return list<array{name: string, start_date: string, end_date: string}>
     */
    public static function terms(Institution $school, ?Carbon $day = null): array
    {
        if (! empty($school->academic_terms)) {
            return array_values($school->academic_terms);
        }

        $day ??= self::today($school);
        $year = $day->month >= 7 ? $day->year : $day->year - 1;

        return [
            ['name' => __('school.calendar.term_1'), 'start_date' => "{$year}-09-01", 'end_date' => ($year + 1).'-01-31'],
            ['name' => __('school.calendar.term_2'), 'start_date' => ($year + 1).'-02-01', 'end_date' => ($year + 1).'-06-30'],
        ];
    }

    /**
     * The term running today (or the last one that started, between terms), with the week
     * number counted from its first day.
     *
     * @return array{name: string, start_date: string, end_date: string, current_week: ?int, total_weeks: int, in_session: bool, is_default: bool}|null
     */
    public static function current(Institution $school): ?array
    {
        $today = self::today($school);
        $started = array_filter(self::terms($school, $today), fn (array $t): bool => $t['start_date'] <= $today->toDateString());
        if ($started === []) {
            return null;
        }

        usort($started, fn (array $a, array $b): int => strcmp($b['start_date'], $a['start_date']));
        $term = $started[0];
        $start = Carbon::parse($term['start_date'], $school->timezone ?: config('app.timezone'))->startOfDay();
        $end = Carbon::parse($term['end_date'], $school->timezone ?: config('app.timezone'))->startOfDay();
        $inSession = $today->lte($end);

        return [
            ...$term,
            'current_week' => $inSession ? intdiv((int) $start->diffInDays($today), 7) + 1 : null,
            'total_weeks' => intdiv((int) $start->diffInDays($end), 7) + 1,
            'in_session' => $inSession,
            'is_default' => empty($school->academic_terms),
        ];
    }

    /**
     * First day of the current term (for the «this_term» report period).
     */
    public static function termStart(Institution $school): Carbon
    {
        $term = self::current($school);
        $tz = $school->timezone ?: config('app.timezone');

        return $term === null ? self::today($school)->subDays(29) : Carbon::parse($term['start_date'], $tz)->startOfDay();
    }

    /**
     * First day of the school year (the first term of the year).
     */
    public static function yearStart(Institution $school): Carbon
    {
        $terms = self::terms($school);
        usort($terms, fn (array $a, array $b): int => strcmp($a['start_date'], $b['start_date']));

        return Carbon::parse($terms[0]['start_date'], $school->timezone ?: config('app.timezone'))->startOfDay();
    }

    /**
     * @return list<int>
     */
    public static function weekend(Institution $school): array
    {
        return $school->weekend_days === null ? self::DEFAULT_WEEKEND : array_map('intval', $school->weekend_days);
    }

    public static function isWorkingDay(Institution $school, Carbon $day): bool
    {
        if (in_array($day->dayOfWeek, self::weekend($school), true)) {
            return false;
        }
        $date = $day->toDateString();
        foreach ($school->holidays ?? [] as $holiday) {
            if ($date >= $holiday['start_date'] && $date <= ($holiday['end_date'] ?? $holiday['start_date'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Working days between two moments (for «يوم عمل»), fractional days kept for the partial ends.
     */
    public static function workingDaysBetween(Institution $school, Carbon $from, Carbon $to): float
    {
        $tz = $school->timezone ?: config('app.timezone');
        $from = $from->copy()->setTimezone($tz);
        $to = $to->copy()->setTimezone($tz);
        $days = 0.0;

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            if (! self::isWorkingDay($school, $day)) {
                continue;
            }
            $start = $day->copy()->max($from);
            $end = $day->copy()->endOfDay()->min($to);
            $days += max(0, $start->diffInSeconds($end)) / 86400;
        }

        return round($days, 1);
    }

    public static function today(Institution $school): Carbon
    {
        return Carbon::now($school->timezone ?: config('app.timezone'))->startOfDay();
    }
}
