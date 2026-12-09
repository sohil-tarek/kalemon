<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\SchoolGroupResource;
use App\Models\LearnerGroup;
use App\Services\Portal\SchoolContext;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;

/**
 * The school's class groups. `?for=student-assign` (the add-student form) gets the same list.
 */
class GroupController extends Controller
{
    public function index(SchoolContext $context): AnonymousResourceCollection
    {
        $groups = LearnerGroup::query()
            ->where('institution_id', $context->schoolId())
            ->with(['course:id,name', 'teachers.user:id,name'])
            ->withCount('learners')
            ->orderBy('name')
            ->get();

        return SchoolGroupResource::collection($groups);
    }
}
