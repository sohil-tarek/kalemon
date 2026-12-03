<?php

namespace App\Models;

use App\Enums\ImportGoal;
use App\Enums\ImportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An Excel course upload. Always lands in a new draft version (rule 20).
 */
#[Fillable(['goal', 'course_id', 'file_media_id', 'status', 'validation_report', 'resulting_version_id', 'uploaded_by'])]
class ExcelImport extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'goal' => ImportGoal::class,
            'status' => ImportStatus::class,
            'validation_report' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'file_media_id');
    }

    /**
     * @return BelongsTo<CourseVersion, $this>
     */
    public function resultingVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'resulting_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
