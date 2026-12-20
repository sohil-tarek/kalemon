<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * JSON:API style pagination: ?page[number]=2&page[size]=50 (docs/api-conventions.md §6).
 */
class JsonApiPagination
{
    public const DEFAULT_SIZE = 25;

    /** Groups, students, teachers, staff and parents tables. */
    public const SCHOOL_LIST_SIZE = 20;

    /** Platform team, institutions, learners, audit log, questions, exams and divisions lists. */
    public const PLATFORM_LIST_SIZE = 20;

    public const MAX_SIZE = 100;

    public static function paginate(Builder|QueryBuilder $query, Request $request, int $defaultSize = self::DEFAULT_SIZE): LengthAwarePaginator
    {
        $size = (int) $request->input('page.size', $defaultSize);
        $number = (int) $request->input('page.number', 1);

        return $query
            ->paginate(max(1, min($size, self::MAX_SIZE)), ['*'], 'page[number]', max(1, $number))
            ->appends($request->except('page.number'));
    }
}
