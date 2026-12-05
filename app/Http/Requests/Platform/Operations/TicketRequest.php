<?php

namespace App\Http\Requests\Platform\Operations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Open (POST) or edit (PATCH) a support ticket. A learner_id grants the assignee access to
 * that learner's data while the ticket is open.
 */
class TicketRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        if ($this->isMethod('patch')) {
            return [
                'reason' => ['sometimes', 'required', 'string', 'max:2000'],
                'assigned_to' => ['sometimes', 'required', 'integer'],
            ];
        }

        return [
            'reason' => ['required', 'string', 'max:2000'],
            'institution_id' => ['nullable', 'integer', Rule::exists('institutions', 'id')],
            'learner_id' => ['nullable', 'integer', Rule::exists('learners', 'id')],
            'school_request_id' => ['nullable', 'integer', Rule::exists('school_requests', 'id')],
            'assigned_to' => ['nullable', 'integer'],
        ];
    }
}
