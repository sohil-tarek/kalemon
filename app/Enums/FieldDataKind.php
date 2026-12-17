<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Data kind of a content-type field.
 */
enum FieldDataKind: string
{
    use HasLabel;

    case Url = 'url';
    case Text = 'text';
    case RichText = 'rich_text';
    case Image = 'image';
    case ImageText = 'image_text';
    case VideoFile = 'video_file';
    case AudioFile = 'audio_file';
    case ArchiveFile = 'archive_file';
    case TranscriptFile = 'transcript_file';
    case Duration = 'duration';
    case BankItems = 'bank_items';
    case Number = 'number';
    case Exam = 'exam';
    case LanguageList = 'language_list';
}
