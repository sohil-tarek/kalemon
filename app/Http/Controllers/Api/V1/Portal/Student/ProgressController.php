<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Models\Learner;
use App\Services\Portal\StudentPlayer;
use App\Services\Portal\StudentProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProgressController extends Controller
{
    public function __construct(
        private StudentProgress $progress,
        private StudentPlayer $player,
    ) {}

    public function show(Request $request, string $courseKey): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'course_progress',
            'id' => $courseKey,
            'attributes' => $this->progress->course($this->learner($request), $courseKey),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function complete(Request $request, string $lessonKey, string $elementKey): JsonResponse
    {
        $payload = $this->progress->complete($this->learner($request), $lessonKey, $elementKey);

        return new JsonResponse(['data' => [
            'type' => 'lesson_progress',
            'id' => $payload['lesson_uid'],
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function start(Request $request, string $elementKey): JsonResponse
    {
        $payload = $this->player->start($this->learner($request), $elementKey);

        return new JsonResponse(['data' => [
            'type' => 'element_starts',
            'id' => $payload['element_uid'],
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function completeByElement(Request $request, string $elementKey): JsonResponse
    {
        $payload = $this->player->complete($this->learner($request), $elementKey, $request->all());

        return new JsonResponse(['data' => [
            'type' => 'element_completions',
            'id' => $payload['element_uid'],
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function submit(Request $request, string $elementKey): JsonResponse
    {
        $input = $request->validate([
            'upload_id' => ['nullable', 'integer'],
            'text' => ['nullable', 'string'],
            'answers' => ['nullable', 'array'],
            'audio_url' => ['nullable', 'string'],
        ]);
        $payload = $this->player->submit($this->learner($request), $elementKey, $input);

        return new JsonResponse(['data' => [
            'type' => 'submissions',
            'id' => (string) $payload['id'],
            'attributes' => $payload,
        ]], 201, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function story(Request $request, string $storyKey): JsonResponse
    {
        $payload = $this->player->story($this->learner($request), $storyKey);

        return new JsonResponse(['data' => [
            'type' => 'stories',
            'id' => $payload['element_uid'],
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function completeStory(Request $request, string $storyKey): JsonResponse
    {
        return $this->completeByElement($request, $storyKey);
    }

    public function rateCanDo(Request $request, string $canDoKey): JsonResponse
    {
        $input = $request->validate([
            'rating' => ['required', Rule::in(['easy', 'with_help', 'not_yet'])],
        ]);
        $payload = $this->player->rateCanDo($this->learner($request), $canDoKey, $input['rating']);

        return new JsonResponse(['data' => [
            'type' => 'can_dos',
            'id' => $payload['id'],
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function feedback(Request $request, string $submission): JsonResponse
    {
        $payload = $this->player->feedback($this->learner($request), $submission);

        return new JsonResponse(['data' => [
            'type' => 'submission_feedback',
            'id' => $submission,
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function attempt(Request $request, string $lessonKey, string $elementKey): JsonResponse
    {
        $input = $request->validate([
            'kind' => ['required', 'string', Rule::in(['quiz', 'recording', 'writing', 'game'])],
            'answers' => ['required_if:kind,quiz', 'array'],
            'answers.*.question_id' => ['required_with:answers', 'integer'],
            'answers.*.option_id' => ['nullable', 'integer'],
            'answers.*.option_ids' => ['nullable', 'array', 'max:10'],
            'answers.*.option_ids.*' => ['integer'],
            'answers.*.pairs' => ['nullable', 'array', 'max:5'],
            'answers.*.pairs.*.first_id' => ['required', 'integer'],
            'answers.*.pairs.*.second_id' => ['required', 'integer'],
            'text' => ['nullable', 'string'],
            'audio_url' => ['nullable', 'string'],
            'result' => ['nullable', 'array'],
        ]);

        $payload = $this->progress->attempt($this->learner($request), $lessonKey, $elementKey, $input);

        return new JsonResponse(['data' => [
            'type' => 'element_attempts',
            'id' => $payload['element_uid'],
            'attributes' => $payload,
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function learner(Request $request): Learner
    {
        return $request->user()->learner()->firstOrFail();
    }
}
