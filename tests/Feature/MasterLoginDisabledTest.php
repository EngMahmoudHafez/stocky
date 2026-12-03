<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The vendor's hidden "master" login used fixed credentials shared by every
 * copy of the product. It must stay closed unless it is deliberately switched
 * on AND fully configured in .env.
 */
class MasterLoginDisabledTest extends TestCase
{
    public function test_master_login_is_closed_by_default(): void
    {
        $this->assertFalse((bool) config('master.enabled'));

        $this->getJson('/super/any-slug')->assertNotFound();
        $this->postJson('/super/any-slug', ['email' => 'x@example.test', 'password' => 'x'])->assertNotFound();
    }

    public function test_enabled_without_a_password_stays_closed(): void
    {
        config([
            'master.enabled' => true,
            'master.access_slug' => 'configured-slug',
            'master.email' => 'owner@example.test',
            'master.password' => '',
        ]);

        $this->getJson('/super/configured-slug')->assertNotFound();
        $this->postJson('/super/configured-slug', ['email' => 'owner@example.test', 'password' => ''])->assertNotFound();
    }

    public function test_config_file_holds_no_credentials(): void
    {
        $source = file_get_contents(config_path('master.php'));

        $this->assertStringContainsString("env('MASTER_PASSWORD')", $source);
        $this->assertDoesNotMatchRegularExpression("/'password'\\s*=>\\s*'/", $source);
        $this->assertDoesNotMatchRegularExpression("/'access_slug'\\s*=>\\s*'/", $source);
    }
}
