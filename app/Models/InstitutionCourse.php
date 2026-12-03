<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivot: a course switched on (or off) for an institution.
 */
#[Table(name: 'institution_course')]
#[Fillable(['institution_id', 'course_id', 'is_enabled', 'enabled_at', 'disabled_at', 'enabled_by'])]
class InstitutionCourse extends Pivot
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'enabled_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }
}
