<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Services\Portal\StudentQuizzes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuizController extends Controller
{
    use StudentJson;

    public function __construct(private StudentQuizzes $quizzes) {}

    public function start(Request $request, string $quiz): JsonResponse
    {
        $payload = $this->quizzes->start($this->learner($request), $quiz);

        return $this->json('quiz_attempts', $payload['id'], $payload, [], 201);
    }

    public function answer(Request $request, string $attempt): JsonResponse
    {
        $input = $request->validate([
            'question_id' => ['required', 'integer'],
            'answer' => ['nullable'],
            'option_id' => ['nullable', 'integer'],
            'option_ids' => ['nullable', 'array', 'max:10'],
            'option_ids.*' => ['integer'],
            'pairs' => ['nullable', 'array', 'max:5'],
            'pairs.*.first_id' => ['required', 'integer'],
            'pairs.*.second_id' => ['required', 'integer'],
        ]);
        $payload = $this->quizzes->answer($this->learner($request), $attempt, $input);

        return $this->json('quiz_answers', $payload['question_id'], $payload);
    }

    public function finish(Request $request, string $attempt): JsonResponse
    {
        return $this->json('quiz_attempts', $attempt, $this->quizzes->finish($this->learner($request), $attempt));
    }

    public function show(Request $request, string $attempt): JsonResponse
    {
        return $this->json('quiz_attempts', $attempt, $this->quizzes->show($this->learner($request), $attempt));
    }

    public function showLesson(Request $request, string $attempt): JsonResponse
    {
        return $this->json('lesson_attempts', $attempt, $this->quizzes->showLesson($this->learner($request), $attempt));
    }
}
