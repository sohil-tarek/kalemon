<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Question type: the single list used by the API, the bank's create form and its type filter
 * (GET /enums → question_type).
 */
enum QuestionType: string
{
    use HasLabel;

    case MultipleChoice = 'multiple_choice';
    case MultipleSelect = 'multiple_select';
    case TrueFalse = 'true_false';
    case Matching = 'matching';
    case Ordering = 'ordering';
    case DragDrop = 'drag_drop';
    case Dropdown = 'dropdown';
    case AudioDiscrimination = 'audio_discrimination';
    case VoiceRecording = 'voice_recording';

    /**
     * Options come in pairs (match_key + side): matching and drag-and-drop.
     */
    public function hasPairs(): bool
    {
        return in_array($this, [self::Matching, self::DragDrop], true);
    }
}
