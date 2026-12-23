<?php

namespace App\Models;

use Database\Factories\LearnerUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file the student uploaded for a recording, canvas, message or family task.
 */
#[Fillable(['learner_id', 'institution_id', 'purpose', 'path', 'mime', 'size', 'duration_sec'])]
class LearnerUpload extends Model
{
    /** @use HasFactory<LearnerUploadFactory> */
    use HasFactory;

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

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }
}
