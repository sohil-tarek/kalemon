<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HomeAndCorsTest extends TestCase
{
    #[Test]
    public function the_root_url_describes_the_api(): void
    {
        $this->getJson('/')
            ->assertOk()
            ->assertJsonPath('version', 'v1')
            ->assertJsonPath('base_url', url('/api/v1'));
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
