<?php

namespace App\Http\Requests\Portal\School;

use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Models\ReportSchedule;
use App\Services\Portal\SchoolContext;
use App\Services\Reports\ReportBuilder;
use App\Services\Reports\ReportFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) or change (PATCH) a report schedule.
 *
 * `send_at`: "sunday_07:00" (weekly: a weekday and a time) or "first_of_month_07:00" (monthly and
 * quarterly; the time may be left out = 07:00). It must match the frequency.
 */
class ReportScheduleRequest extends FormRequest
{
    private const SEND_AT = '/^(?:(sunday|monday|tuesday|wednesday|thursday|friday|saturday)|first_of_month)(?:_([01]\d|2[0-3]):([0-5]\d))?$/';

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $schoolId = app(SchoolContext::class)->schoolId();

        return [
            'report_id' => [...$presence, Rule::in(array_keys(ReportBuilder::CATALOG))],
            'frequency' => [...$presence, Rule::in(['weekly', 'monthly', 'quarterly'])],
            'format' => [...$presence, Rule::in(['pdf', 'xlsx'])],
            'send_at' => [...$presence, 'string', 'regex:'.self::SEND_AT],
            'recipient_ids' => [...$presence, 'array', 'min:1', 'max:30'],
            'recipient_ids.*' => ['integer', 'distinct', Rule::exists('institution_members', 'id')
                ->where('institution_id', $schoolId)
                ->whereIn('role', array_map(fn (InstitutionRole $r) => $r->value, InstitutionRole::staff()))
                ->where('status', UserStatus::Active->value)],
            'use_current_filters' => ['sometimes', 'boolean'],
            'filters' => ['sometimes', 'array'],
            'filters.period' => ['sometimes', Rule::in(ReportFilters::PERIODS)],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $frequency = $this->input('frequency', $this->current()?->frequency);
            $sendAt = $this->input('send_at');
            if ($sendAt === null && $this->has('frequency')) {
                $validator->errors()->add('send_at', __('reports.send_at_required'));

                return;
            }
            if ($sendAt !== null) {
                $weekly = ! str_starts_with($sendAt, 'first_of_month');
                if ($weekly !== ($frequency === 'weekly')) {
                    $validator->errors()->add('send_at', __('reports.send_at_mismatch'));
                }
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('reports.schedule_attributes');
    }

    /**
     * @return array<string, mixed>
     */
    public function scheduleData(): array
    {
        $data = $this->safe()->only(['report_id', 'frequency', 'format']);

        if ($this->has('send_at')) {
            preg_match(self::SEND_AT, $this->validated('send_at'), $m);
            $data['weekday'] = ($m[1] ?? '') !== '' ? array_search($m[1], ReportSchedule::WEEKDAYS, true) : null;
            $data['send_time'] = isset($m[2]) && $m[2] !== '' ? $m[2].':'.$m[3] : '07:00';
        }

        if ($this->has('recipient_ids')) {
            $data['recipient_ids'] = array_map('intval', $this->validated('recipient_ids'));
        }

        // A snapshot of the filters, never a reference: later changes on the page do not touch it.
        if ($this->has('filters') || $this->isMethod('post')) {
            $data['filters'] = $this->boolean('use_current_filters', true)
                ? ReportFilters::from((array) $this->input('filters', []))->toArray()
                : (new ReportFilters)->toArray();
        }

        return $data;
    }

    private function current(): ?ReportSchedule
    {
        return $this->route('schedule') === null ? null : ReportSchedule::query()->find($this->route('schedule'));
    }
}
