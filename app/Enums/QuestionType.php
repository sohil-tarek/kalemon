<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Question type.
 */
enum QuestionType: string
{
    use HasLabel;

    case MultipleChoice = 'multiple_choice';
    case AudioDiscrimination = 'audio_discrimination';
    case TrueFalse = 'true_false';
    case Ordering = 'ordering';
    case Matching = 'matching';
    case VoiceRecording = 'voice_recording';
}
