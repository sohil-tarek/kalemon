<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HomeAndCorsTest extends TestCase
{
    #[Test]
    public function the_api_url_describes_the_api(): void
    {
        $this->getJson('/api')
            ->assertOk()
            ->assertJsonPath('version', 'v1')
            ->assertJsonPath('base_url', url('/api/v1'));
    }

    #[Test]
    public function without_a_frontend_build_the_root_describes_the_api(): void
    {
        config(['kalemon.frontend_index' => storage_path('framework/testing/no-frontend.html')]);

        $this->getJson('/')->assertOk()->assertJsonPath('version', 'v1');
        $this->get('/tests')->assertNotFound();
    }

    #[Test]
    public function the_frontend_build_opens_on_the_root_and_on_its_own_paths(): void
    {
        $index = storage_path('framework/testing/frontend-index.html');
        File::ensureDirectoryExists(dirname($index));
        File::put($index, '<!doctype html><div id="root"></div>');
        config(['kalemon.frontend_index' => $index]);

        foreach (['/', '/tests?course=3', '/courses/3/units/abc'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertHeader('Content-Type', 'text/html; charset=utf-8')
                ->assertSee('<div id="root"></div>', false)
                ->assertCookieMissing(config('session.cookie'));
        }

        $this->getJson('/api')->assertOk()->assertJsonPath('version', 'v1');
        $this->getJson('/api/v1/nothing-here')->assertNotFound()->assertJsonPath('errors.0.code', 'NOT_FOUND');
        $this->getJson('/up')->assertOk();

        File::delete($index);
    }

    #[Test]
    public function the_school_portal_build_opens_under_school_and_the_platform_build_stays_on_the_root(): void
    {
        $platform = storage_path('framework/testing/frontend-index.html');
        $school = storage_path('framework/testing/school-index.html');
        File::ensureDirectoryExists(dirname($platform));
        File::put($platform, '<div id="platform"></div>');
        File::put($school, '<div id="school"></div>');
        config(['kalemon.frontend_index' => $platform, 'kalemon.school_frontend_index' => $school]);

        foreach (['/school', '/school/', '/school/teacher/classes/3', '/school/invitations/abc'] as $path) {
            $this->get($path)->assertOk()->assertSee('<div id="school"></div>', false)->assertCookieMissing(config('session.cookie'));
        }

        foreach (['/', '/schools', '/institutions/3'] as $path) {
            $this->get($path)->assertOk()->assertSee('<div id="platform"></div>', false);
        }

        File::delete($school);
        $this->get('/school/login')->assertNotFound();

        File::delete($platform);
    }

    #[Test]
    public function a_frontend_on_another_domain_passes_the_cors_preflight(): void
    {
        $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://my-frontend.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
