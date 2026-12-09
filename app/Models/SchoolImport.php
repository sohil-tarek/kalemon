<?php

namespace App\Models;

use App\Enums\StudentImportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Students or teachers (`kind`) uploaded from a CSV / XLSX file by a school:
 * upload → validate → commit.
 */
#[Fillable(['institution_id', 'kind', 'uploaded_by', 'disk', 'path', 'original_name', 'status', 'headers', 'mapping', 'report', 'result'])]
class SchoolImport extends Model
{
    public const STUDENTS = 'students';

    public const TEACHERS = 'teachers';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StudentImportStatus::class,
            'headers' => 'array',
            'mapping' => 'array',
            'report' => 'array',
            'result' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }
}
