<?php

namespace App\Models\Concerns;

use App\Enums\VersionStatus;
use App\Models\CourseVersion;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Shared behaviour of versioned content rows (divisions, units, outcomes, lessons, elements, vocabulary).
 *
 * Each row belongs to one course version and has a stable ULID `uid` that is kept when a new
 * draft is copied from the published version (docs/database.md §0, decision 2). The `uid` is
 * only generated when it is empty, so copied rows keep theirs. Routes bind on `uid`.
 */
trait Versioned
{
    use HasUlids;

    /**
     * Columns that receive a generated ULID.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uid';
    }

    /**
     * @return BelongsTo<CourseVersion, $this>
     */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }

    /**
     * Rows that belong to the given course version.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inVersion(Builder $query, CourseVersion|int $version): void
    {
        $query->where('course_version_id', $version instanceof CourseVersion ? $version->getKey() : $version);
    }

    /**
     * Copy this row into another course version, keeping its `uid`.
     *
     * Eloquent's replicate() drops unique-id columns, so the uid is restored here. The copy is
     * not saved; the caller remaps the other foreign keys (e.g. unit_id) before saving it.
     *
     * @param  list<string>|null  $except
     */
    public function replicateIntoVersion(CourseVersion|int $version, ?array $except = null): static
    {
        $copy = $this->replicate($except);
        $copy->uid = $this->uid;
        $copy->course_version_id = $version instanceof CourseVersion ? $version->getKey() : $version;

        return $copy;
    }

    /**
     * Whether this row may be changed (only rows of the draft version can be).
     */
    public function isEditable(): bool
    {
        return $this->courseVersion?->status === VersionStatus::Draft;
    }
}
