<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Http\Requests\Platform\Content\VocabularyItemRequest;
use App\Http\Resources\VocabularyItemResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\VocabularyItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * The vocabulary list of a division (المفردات من قائمة المستوى). Filter: filter[division]=<uid>.
 * Every word needs human audio before publishing (rule 7).
 */
class VocabularyItemController extends ContentController
{
    protected function model(): string
    {
        return VocabularyItem::class;
    }

    protected function resource(): string
    {
        return VocabularyItemResource::class;
    }

    protected function parameter(): string
    {
        return 'vocabularyItem';
    }

    protected function parent(): ?array
    {
        return ['division', 'divisions', 'division_id'];
    }

    protected function scopeList(Builder $query): void
    {
        $query->with('division:id,uid');
    }

    #[Authorize('update', 'course')]
    public function store(VocabularyItemRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        $division = Division::query()->inVersion($version)->where('uid', $request->input('division_uid'))->firstOrFail();

        return $this->created($this->editor->create($version, VocabularyItem::class, [
            ...$request->safe()->except('division_uid'),
            'division_id' => $division->id,
        ]));
    }

    #[Authorize('update', 'course')]
    public function update(VocabularyItemRequest $request, Course $course, CourseVersion $version, VocabularyItem $vocabularyItem): VocabularyItemResource
    {
        return new VocabularyItemResource($this->editor->update($vocabularyItem, $request->validated()));
    }
}
