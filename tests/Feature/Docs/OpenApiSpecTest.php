<?php

namespace Tests\Feature\Docs;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Keeps the specs in step with routes/api: every API endpoint must be documented, and a spec
 * must not document endpoints that do not exist. /portal/* (school portal) lives in
 * docs/openapi-school.yaml; /portal/teacher/* in docs/openapi-teacher.yaml; /portal/student/*
 * in docs/openapi-student.yaml; everything else (admin dashboard) in docs/openapi.yaml.
 * The student spec may also repeat the shared portal login routes a student uses.
 */
class OpenApiSpecTest extends TestCase
{
    /** @var list<string> */
    private const STUDENT_AUTH = [
        'POST /portal/auth/login',
        'GET /portal/auth/me',
        'PATCH /portal/auth/me',
        'PUT /portal/auth/password',
        'POST /portal/auth/logout',
    ];

    #[Test]
    public function swagger_ui_and_the_spec_are_served(): void
    {
        $this->get('/docs')->assertOk()->assertSee('swagger-ui', false);
        $this->get('/docs/openapi.yaml')->assertOk()->assertSee('openapi: 3.1.0', false);
        $this->get('/docs/school')->assertOk()->assertSee('school\\/openapi.yaml', false);
        $this->get('/docs/school/openapi.yaml')->assertOk()->assertSee('Kalemon School Portal API', false);
        $this->get('/docs/school/teacher')->assertOk()->assertSee('teacher\\/openapi.yaml', false);
        $this->get('/docs/school/teacher/openapi.yaml')->assertOk()->assertSee('Kalemon Teacher Portal API', false);
        $this->get('/docs/school/student')->assertOk()->assertSee('student\\/openapi.yaml', false);
        $this->get('/docs/school/student/openapi.yaml')->assertOk()->assertSee('Kalemon Student Portal API', false);
    }

    #[Test]
    public function every_api_route_is_documented_and_nothing_else_is(): void
    {
        $routes = $this->apiOperations();
        $teacher = array_values(array_filter($routes, fn (string $operation): bool => $this->isTeacher($operation)));
        $student = array_values(array_filter($routes, fn (string $operation): bool => $this->isStudent($operation)));
        $portal = array_values(array_filter($routes, fn (string $operation): bool => $this->isPortal($operation) && ! $this->isTeacher($operation) && ! $this->isStudent($operation)));
        $admin = array_values(array_diff($routes, $portal, $teacher, $student));

        $this->assertDocumented('openapi.yaml', $admin);
        $this->assertDocumented('openapi-school.yaml', $portal);
        $this->assertDocumented('openapi-teacher.yaml', $teacher);

        $studentDocumented = $this->documentedOperations('openapi-student.yaml');
        $studentExpected = array_values(array_unique([...$student, ...self::STUDENT_AUTH]));
        sort($studentExpected);
        $this->assertSame([], array_values(array_diff($studentExpected, $studentDocumented)), 'These student API routes are missing from docs/openapi-student.yaml.');
        $this->assertSame([], array_values(array_diff($studentDocumented, $studentExpected)), 'docs/openapi-student.yaml documents routes that do not exist or belong to another spec.');
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertDocumented(string $file, array $expected): void
    {
        $documented = $this->documentedOperations($file);

        $this->assertSame([], array_values(array_diff($expected, $documented)), "These API routes are missing from docs/{$file}.");
        $this->assertSame([], array_values(array_diff($documented, $expected)), "docs/{$file} documents routes that do not exist or belong to the other spec.");
    }

    private function isPortal(string $operation): bool
    {
        return Str::startsWith(Str::after($operation, ' '), '/portal/');
    }

    private function isTeacher(string $operation): bool
    {
        return Str::startsWith(Str::after($operation, ' '), '/portal/teacher/');
    }

    private function isStudent(string $operation): bool
    {
        return Str::startsWith(Str::after($operation, ' '), '/portal/student/');
    }

    /**
     * @return list<string> e.g. "POST /platform/team/{}/suspend"
     */
    private function documentedOperations(string $file): array
    {
        $spec = Yaml::parseFile(base_path('docs/'.$file));
        $operations = [];

        foreach ($spec['paths'] as $path => $item) {
            foreach (array_keys($item) as $method) {
                if (in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    $operations[] = strtoupper($method).' '.$this->normalise($path);
                }
            }
        }

        sort($operations);

        return $operations;
    }

    /**
     * @return list<string>
     */
    private function apiOperations(): array
    {
        $operations = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => Str::startsWith($route->uri(), 'api/v1/'))
            ->flatMap(fn (Route $route): array => collect($route->methods())
                ->reject(fn (string $method): bool => in_array($method, ['HEAD', 'OPTIONS'], true))
                ->map(fn (string $method): string => $method.' '.$this->normalise(Str::after($route->uri(), 'api/v1')))
                ->all())
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $operations;
    }

    private function normalise(string $path): string
    {
        return preg_replace('/\{[^}]+\}/', '{}', '/'.ltrim($path, '/'));
    }
}
