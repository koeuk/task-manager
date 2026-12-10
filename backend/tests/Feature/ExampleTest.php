<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_health_endpoint_returns_a_successful_response(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_pages_return_service_unavailable_without_a_frontend_build(): void
    {
        $this->app->usePublicPath(sys_get_temp_dir().'/task-manager-spa-'.Str::uuid());

        $this->get('/')->assertStatus(503)->assertSee('Frontend not built yet.');
        $this->get('/projects/1')->assertStatus(503);
    }

    public function test_pages_serve_the_frontend_build_without_caching_it(): void
    {
        $publicPath = sys_get_temp_dir().'/task-manager-spa-'.Str::uuid();
        $this->app->usePublicPath($publicPath);
        File::ensureDirectoryExists($publicPath.'/app');
        File::put($publicPath.'/app/index.html', '<html><body>Task Manager</body></html>');

        try {
            foreach (['/', '/projects/1', '/admin/users'] as $path) {
                $this->get($path)->assertOk()->assertSee('Task Manager')
                    ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
                    ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
            }
            $this->getJson('/api/missing')->assertNotFound();
        } finally {
            File::deleteDirectory($publicPath);
        }
    }
}
