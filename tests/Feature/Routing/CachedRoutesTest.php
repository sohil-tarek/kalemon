<?php

namespace Tests\Feature\Routing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The server runs `php artisan optimize`, which caches the routes. A cached app never loads the
 * route files, so a Route::bind() written there disappears in production and its parameter arrives
 * as a plain string (this broke /units/{unit}, lesson filters and the whole content tree with 500).
 */
class CachedRoutesTest extends TestCase
{
    private const BOUND_PARAMETERS = [
        'member', 'admin', 'learner', 'enrollment', 'axis', 'course', 'version',
        'division', 'unit', 'unitOutcome', 'lesson', 'lessonOutcome', 'element', 'vocabularyItem',
        'proposal', 'media', 'question', 'exam',
    ];

    #[Test]
    public function route_files_declare_no_bindings(): void
    {
        foreach (File::allFiles(base_path('routes')) as $file) {
            if ($file->getFilename() === 'bindings.php') {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression(
                '/Route::(bind|model)\(/',
                $file->getContents(),
                "{$file->getRelativePathname()} declares a route binding; put it in routes/api/v1/bindings.php so it survives route caching.",
            );
        }
    }

    #[Test]
    public function bindings_exist_when_routes_are_cached(): void
    {
        $cache = sys_get_temp_dir().'/kalemon-routes-'.uniqid().'.php';

        $result = Process::path(base_path())
            ->env(['APP_ROUTES_CACHE' => $cache])
            ->run([PHP_BINARY, 'artisan', 'route:cache']);
        $this->assertTrue($result->successful(), $result->errorOutput());

        $this->withEnvironment('APP_ROUTES_CACHE', $cache, function (): void {
            $this->refreshApplication();
            $this->assertTrue($this->app->routesAreCached());

            foreach (self::BOUND_PARAMETERS as $parameter) {
                $this->assertNotNull($this->app['router']->getBindingCallback($parameter), "{{$parameter}} is not bound when routes are cached.");
            }

            // Closure routes must still work from the cache (the docs specs gave 500 once).
            $this->get('/docs/openapi.yaml')->assertOk();
            $this->get('/docs/school/openapi.yaml')->assertOk();
            $this->get('/docs/school/student/openapi.yaml')->assertOk();
            $this->getJson('/api')->assertOk();
            $this->get('/school/login')->assertNotFound(); // no school build here: 404, not 500
        });

        @unlink($cache);
    }

    private function withEnvironment(string $key, string $value, callable $callback): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;

        try {
            $callback();
        } finally {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            $this->refreshApplication();
        }
    }
}
