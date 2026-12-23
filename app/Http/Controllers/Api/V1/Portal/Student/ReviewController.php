<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Services\Portal\StudentReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    use StudentJson;

    public function __construct(private StudentReview $review) {}

    public function index(Request $request): JsonResponse
    {
        $rows = collect($this->review->due($this->learner($request)))
            ->map(fn (array $card): array => $this->row('review_cards', $card['word_id'], $card))
            ->all();

        return $this->list($rows);
    }

    public function answer(Request $request, string $word): JsonResponse
    {
        $data = $request->validate(['known' => ['required', 'boolean']]);
        $payload = $this->review->answer($this->learner($request), $word, (bool) $data['known']);

        return $this->json('review_cards', $word, $payload);
    }

    public function complete(Request $request): JsonResponse
    {
        return $this->json('review_runs', 'today', $this->review->complete($this->learner($request)));
    }
}
