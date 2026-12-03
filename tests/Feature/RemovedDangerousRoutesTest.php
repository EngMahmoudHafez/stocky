<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Routes that let a logged-in user run code on the server or replace the
 * customised application with the vendor release must not exist.
 */
class RemovedDangerousRoutesTest extends TestCase
{
    public function test_module_zip_upload_and_one_click_update_are_gone(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->all();

        foreach (['api/upload_module', 'api/one_click_update', 'api/update/preflight', 'api/update/progress'] as $uri) {
            $this->assertNotContains($uri, $uris, "$uri must not be routed");
        }
    }

    public function test_module_toggle_still_requires_login(): void
    {
        $this->postJson('/api/update_status_module', ['name' => 'X', 'status' => 1])->assertStatus(401);
        $this->getJson('/api/get_modules_info')->assertStatus(401);
    }
}
