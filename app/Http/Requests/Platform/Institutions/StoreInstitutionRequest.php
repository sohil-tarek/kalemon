<?php

namespace App\Http\Requests\Platform\Institutions;

use App\Enums\CourseStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The "New institution" wizard. POST /institutions validates every step;
 * POST /institutions/validate?step=N validates one step without saving.
 */
class StoreInstitutionRequest extends FormRequest
{
    public const STEPS = 5;

    protected function prepareForValidation(): void
    {
        if ($this->has('school_admin.email')) {
            $this->merge(['school_admin' => [
                ...(array) $this->input('school_admin'),
                'email' => mb_strtolower(trim((string) $this->input('school_admin.email'))),
            ]]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $steps = [
            1 => [
                'name' => ['required', 'string', 'max:190'],
                'country_code' => ['required', 'string', 'size:2', Rule::exists('countries', 'code')],
                'timezone' => ['required', 'string', 'timezone:all'],
            ],
            2 => [
                'student_seats' => ['required', 'integer', 'min:1', 'max:100000'],
                'teacher_seats' => ['required', 'integer', 'min:1', 'max:10000'],
                'staff_seats' => ['sometimes', 'integer', 'min:0', 'max:10000'],
                'contract_start' => ['required', 'date_format:Y-m-d'],
                'contract_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:contract_start'],
            ],
            3 => [
                'trial' => ['nullable', 'array'],
                'trial.enabled' => ['nullable', 'boolean'],
                'trial.days' => ['nullable', 'required_if_accepted:trial.enabled', 'integer', 'min:1', 'max:90'],
            ],
            4 => [
                'course_ids' => ['nullable', 'array'],
                'course_ids.*' => ['integer', 'distinct', Rule::exists('courses', 'id')->whereNotNull('published_version_id')->whereNot('status', CourseStatus::UnderConstruction->value)],
            ],
            5 => [
                'school_admin' => ['required', 'array'],
                'school_admin.name' => ['required', 'string', 'max:150'],
                'school_admin.email' => ['required', 'string', 'email', 'max:190', Rule::unique('users', 'email')],
            ],
        ];

        $step = $this->step();

        return $step !== null ? $steps[$step] : array_merge(...array_values($steps));
    }

    /**
     * The trial (if any) must end before the contract starts (rule 14).
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->trialDays() || ! $this->filled('contract_start')) {
                return;
            }

            $trialEnds = now()->addDays($this->trialDays())->startOfDay();

            if (Carbon::createFromFormat('Y-m-d', $this->input('contract_start'))->lt($trialEnds)) {
                $validator->errors()->add('contract_start', __('validation.after_or_equal', [
                    'attribute' => __('validation.attributes.contract_start'),
                    'date' => $trialEnds->toDateString(),
                ]));
            }
        }];
    }

    /**
     * The wizard step being checked, or null when the whole wizard is submitted.
     */
    public function step(): ?int
    {
        if (! $this->routeIs('*.institutions.validate')) {
            return null;
        }

        $step = (int) $this->query('step', 0);

        return $step >= 1 && $step <= self::STEPS ? $step : 1;
    }

    public function trialDays(): ?int
    {
        return $this->boolean('trial.enabled') ? (int) $this->input('trial.days') : null;
    }

    /**
     * @return array{name: string, country_code: string, timezone: string, student_seats: int, teacher_seats: int, staff_seats: int,
     *     contract_start: string, contract_end: string, trial_days: int|null, course_ids: list<int>,
     *     school_admin: array{name: string, email: string}}
     */
    public function wizardData(): array
    {
        $validated = $this->validated();

        return [
            'name' => $validated['name'],
            'country_code' => $validated['country_code'],
            'timezone' => $validated['timezone'],
            'student_seats' => (int) $validated['student_seats'],
            'teacher_seats' => (int) $validated['teacher_seats'],
            'staff_seats' => (int) ($validated['staff_seats'] ?? 5),
            'contract_start' => $validated['contract_start'],
            'contract_end' => $validated['contract_end'],
            'trial_days' => $this->trialDays(),
            'course_ids' => array_map('intval', $validated['course_ids'] ?? []),
            'school_admin' => $validated['school_admin'],
        ];
    }
}
