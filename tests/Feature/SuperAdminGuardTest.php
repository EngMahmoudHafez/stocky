<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** The /super platform panel needs a super-admin session on every page but sign-in. */
class SuperAdminGuardTest extends TestCase
{
    public function test_cms_changes_need_a_super_admin_session(): void
    {
        $this->putJson('/super/cms/stats/1', ['value' => 'x'])->assertStatus(401);
        $this->deleteJson('/super/cms/stats/1')->assertStatus(401);
        $this->postJson('/super/cms/stats/1/toggle')->assertStatus(401);
        $this->get('/super/tenants/create')->assertRedirect('/super/login');
    }

    public function test_sign_in_page_is_not_blocked_by_the_guard(): void
    {
        $this->assertNotSame(401, $this->getJson('/super/login')->status());
    }
}
