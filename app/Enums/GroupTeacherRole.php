<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * A teacher's place in a group: the lead teacher (المعلم المسؤول) runs it — opens elements,
 * assigns tasks; the assistant (معلم مساعد, at most one) follows the students only.
 */
enum GroupTeacherRole: string
{
    use HasLabel;

    case Lead = 'lead';
    case Assistant = 'assistant';
}
