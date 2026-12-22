<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['institution_id', 'member_id', 'purpose', 'path', 'mime', 'size', 'duration_sec'])]
class TeacherUpload extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'duration_sec' => 'integer',
        ];
    }
}
