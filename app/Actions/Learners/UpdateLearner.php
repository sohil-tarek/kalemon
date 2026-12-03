<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Models\Learner;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Edits a learner's profile (name, birth year, country).
 */
class UpdateLearner
{
    /**
     * @param  array{name?: string, birth_year?: int|null, country_code?: string|null}  $changes
     */
    public function handle(Learner $learner, array $changes): Learner
    {
        return DB::transaction(function () use ($learner, $changes): Learner {
            $learner->fill($changes);
            $dirty = array_keys($learner->getDirty());

            if ($dirty === []) {
                return $learner;
            }

            $before = collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $learner->getOriginal($key)])->all();
            $learner->save();

            if (array_key_exists('name', $changes) && $learner->user !== null) {
                $learner->user->update(['name' => $learner->name]);
            }

            Audit::record('learner.updated', AuditCategory::Access, $learner, $learner->name, [
                'before' => $before,
                'after' => $learner->only($dirty),
            ]);

            return $learner;
        });
    }
}
