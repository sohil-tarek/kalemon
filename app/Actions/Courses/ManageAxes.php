<?php

namespace App\Actions\Courses;

use App\Enums\ActiveStatus;
use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\Axis;
use App\Models\Course;
use App\Models\Question;
use App\Models\Unit;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Course axes (المحاور). An axis that is used by outcomes, units or questions can only be
 * archived, never deleted (rule 5).
 */
class ManageAxes
{
    /**
     * @param  array{code: string, name: string, color?: string|null}  $data
     */
    public function create(Course $course, array $data): Axis
    {
        return DB::transaction(function () use ($course, $data): Axis {
            $axis = $course->axes()->create([
                'code' => strtoupper($data['code']),
                'name' => $data['name'],
                'color' => $data['color'] ?? null,
                'sort_order' => (int) $course->axes()->max('sort_order') + 1,
                'status' => ActiveStatus::Active,
            ]);

            Audit::record('axis.created', AuditCategory::Content, $axis, "{$course->name} › {$axis->code}");

            return $axis;
        });
    }

    /**
     * @param  array{name?: string, color?: string|null, sort_order?: int}  $changes
     */
    public function update(Axis $axis, array $changes): Axis
    {
        return DB::transaction(function () use ($axis, $changes): Axis {
            $axis->update($changes);
            Audit::record('axis.updated', AuditCategory::Content, $axis, "{$axis->course->name} › {$axis->code}", ['changes' => $changes]);

            return $axis;
        });
    }

    public function archive(Axis $axis): Axis
    {
        return DB::transaction(function () use ($axis): Axis {
            $axis->update(['status' => ActiveStatus::Archived]);
            Audit::record('axis.archived', AuditCategory::Content, $axis, "{$axis->course->name} › {$axis->code}");

            return $axis;
        });
    }

    public function restore(Axis $axis): Axis
    {
        return DB::transaction(function () use ($axis): Axis {
            $axis->update(['status' => ActiveStatus::Active]);
            Audit::record('axis.restored', AuditCategory::Content, $axis, "{$axis->course->name} › {$axis->code}");

            return $axis;
        });
    }

    public function delete(Axis $axis): void
    {
        if ($this->isInUse($axis)) {
            throw BusinessRuleException::make('AXIS_IN_USE');
        }

        DB::transaction(function () use ($axis): void {
            Audit::record('axis.deleted', AuditCategory::Content, $axis->course, "{$axis->course->name} › {$axis->code}");
            $axis->delete();
        });
    }

    public function isInUse(Axis $axis): bool
    {
        return $axis->unitOutcomes()->exists()
            || Unit::query()->where('dominant_axis_id', $axis->id)->exists()
            || Question::query()->where('axis_id', $axis->id)->exists();
    }
}
