<?php

namespace Tests\Feature\Docs;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Keeps docs/openapi.yaml in step with routes/api: every API endpoint must be documented,
 * and the spec must not document endpoints that do not exist.
 */
class OpenApiSpecTest extends TestCase
{
    #[Test]
    public function swagger_ui_and_the_spec_are_served(): void
    {
        $this->get('/docs')->assertOk()->assertSee('swagger-ui', false);
        $this->get('/docs/openapi.yaml')->assertOk()->assertSee('openapi: 3.1.0', false);
    }

    #[Test]
    public function every_api_route_is_documented_and_nothing_else_is(): void
    {
        $documented = $this->documentedOperations();
        $routes = $this->apiOperations();

        $this->assertSame([], array_values(array_diff($routes, $documented)), 'These API routes are missing from docs/openapi.yaml.');
        $this->assertSame([], array_values(array_diff($documented, $routes)), 'docs/openapi.yaml documents routes that do not exist.');
    }

    /**
     * @return list<string> e.g. "POST /platform/team/{}/suspend"
     */
    private function documentedOperations(): array
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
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
