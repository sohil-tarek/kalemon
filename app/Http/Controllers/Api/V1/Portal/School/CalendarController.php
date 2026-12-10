<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\AuditCategory;
use App\Http\Controllers\Controller;
use App\Services\Portal\SchoolCalendar;
use App\Services\Portal\SchoolContext;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * The school's academic calendar: terms («الأسبوع 12 من الفصل»), holidays and weekly days off
 * («يوم عمل»). Until it is saved the defaults apply (terms from 1 Sep and 1 Feb, Fri + Sat off).
 */
class CalendarController extends Controller
{
    public function show(): JsonResponse
    {
        $school = app(SchoolContext::class)->school()->refresh();

        return new JsonResponse(['data' => [
            'type' => 'school-calendar',
            'id' => (string) $school->id,
            'attributes' => [
                'current_term' => SchoolCalendar::current($school),
                'terms' => SchoolCalendar::terms($school),
                'holidays' => array_values($school->holidays ?? []),
                'weekend_days' => SchoolCalendar::weekend($school),
                'timezone' => $school->timezone,
                'is_default' => empty($school->academic_terms),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * { terms: [{name, start_date, end_date}], holidays: [{name, start_date, end_date}], weekend_days: [5, 6] }
     * `terms: []` goes back to the defaults. Audited.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'terms' => ['sometimes', 'array', 'max:4'],
            'terms.*.name' => ['required', 'string', 'max:60'],
            'terms.*.start_date' => ['required', 'date_format:Y-m-d'],
            'terms.*.end_date' => ['required', 'date_format:Y-m-d', 'after:terms.*.start_date'],
            'holidays' => ['sometimes', 'array', 'max:60'],
            'holidays.*.name' => ['required', 'string', 'max:80'],
            'holidays.*.start_date' => ['required', 'date_format:Y-m-d'],
            'holidays.*.end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:holidays.*.start_date'],
            'weekend_days' => ['sometimes', 'array', 'max:3'],
            'weekend_days.*' => ['integer', 'between:0,6', 'distinct'],
        ], [], __('school.calendar.attributes'));

        $validator = validator($data);
        $validator->after(function (Validator $v) use ($data): void {
            $terms = collect($data['terms'] ?? [])->sortBy('start_date')->values();
            foreach ($terms as $i => $term) {
                if ($i > 0 && $term['start_date'] <= $terms[$i - 1]['end_date']) {
                    $v->errors()->add('terms', __('school.calendar.overlap'));
                }
            }
        });
        $validator->validate();

        $school = app(SchoolContext::class)->school();
        $before = $school->only(['academic_terms', 'holidays', 'weekend_days']);
        $changes = array_filter([
            'academic_terms' => array_key_exists('terms', $data) ? (array_values($data['terms']) ?: null) : false,
            'holidays' => array_key_exists('holidays', $data) ? array_values(array_map(fn ($h) => [...$h, 'end_date' => $h['end_date'] ?? $h['start_date']], $data['holidays'])) : false,
            'weekend_days' => array_key_exists('weekend_days', $data) ? array_values(array_map('intval', $data['weekend_days'])) : false,
        ], fn ($v) => $v !== false);

        DB::transaction(function () use ($school, $changes, $before): void {
            $school->update($changes);
            Audit::record('school.settings_calendar_changed', AuditCategory::Institutions, $school, $school->name, ['before' => $before, 'after' => $school->only(array_keys($before))], $school->id);
        });

        return $this->show();
    }
}
