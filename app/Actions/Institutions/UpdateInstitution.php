<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Support\Audit;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Edits an institution's details, seats and contract. Seats can never drop below
 * what the school already uses (rule 12).
 */
class UpdateInstitution
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public function handle(Institution $institution, array $changes): Institution
    {
        if (isset($changes['student_seats']) && $changes['student_seats'] < $institution->usedStudentSeats()) {
            throw BusinessRuleException::make('SEATS_BELOW_USAGE', meta: ['field' => 'student_seats', 'used' => $institution->usedStudentSeats()]);
        }

        if (isset($changes['teacher_seats']) && $changes['teacher_seats'] < $institution->usedTeacherSeats()) {
            throw BusinessRuleException::make('SEATS_BELOW_USAGE', meta: ['field' => 'teacher_seats', 'used' => $institution->usedTeacherSeats()]);
        }

        if (isset($changes['staff_seats']) && $changes['staff_seats'] < $institution->usedStaffSeats()) {
            throw BusinessRuleException::make('SEATS_BELOW_USAGE', meta: ['field' => 'staff_seats', 'used' => $institution->usedStaffSeats()]);
        }

        return DB::transaction(function () use ($institution, $changes): Institution {
            $institution->fill($changes);
            $dirty = array_keys($institution->getDirty());

            if ($dirty === []) {
                return $institution;
            }

            $before = collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $this->plain($institution->getOriginal($key))])->all();
            $institution->save();
            $after = collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $this->plain($institution->{$key})])->all();

            Audit::record('institution.updated', AuditCategory::Institutions, $institution, $institution->name, [
                'before' => $before,
                'after' => $after,
            ]);

            return $institution;
        });
    }

    private function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof CarbonInterface => $value->toDateString(),
            default => $value,
        };
    }
}
