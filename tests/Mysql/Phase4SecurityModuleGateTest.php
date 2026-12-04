<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * The SPA hides switched-off modules (settings.module_flags); their API must
 * refuse too. Only clearly separate verticals are gated; core retail never is.
 */
class Phase4SecurityModuleGateTest extends MysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->retailBasics();
        $this->signIn($this->owner());
    }

    private function flags(?array $flags): void
    {
        DB::table('settings')->update(['module_flags' => $flags === null ? null : json_encode($flags)]);
    }

    public function test_disabled_module_api_is_refused_and_enabling_restores_it(): void
    {
        $this->flags(['hospital' => false, 'projects' => false]);

        $this->getJson('/api/hospital/patients')->assertForbidden()->assertJsonPath('module', 'hospital');
        $this->postJson('/api/hospital/patients', [])->assertForbidden();
        $this->getJson('/api/projects')->assertForbidden();
        $this->getJson('/api/project_milestones')->assertForbidden();
        $this->getJson('/api/tasks')->assertForbidden();

        $this->flags(['hospital' => true, 'projects' => true]);
        $this->assertNotSame(403, $this->getJson('/api/hospital/patients')->status());
        $this->assertNotSame(403, $this->getJson('/api/projects')->status());
    }

    public function test_missing_flags_mean_enabled(): void
    {
        $this->flags(null);
        $this->assertNotSame(403, $this->getJson('/api/hospital/patients')->status());

        $this->flags(['school' => false]);
        $this->assertNotSame(403, $this->getJson('/api/hospital/patients')->status());
    }

    public function test_core_modules_are_never_gated_even_if_flagged_off(): void
    {
        $this->flags(['accounting' => false, 'Store' => false, 'hrm' => false, 'promotions' => false, 'commissions' => false, 'EWallet' => false, 'sales' => false]);

        foreach (['/api/sales', '/api/products', '/api/purchases', '/api/expenses', '/api/employees', '/api/promotions', '/api/store/orders'] as $uri) {
            $this->assertNotSame(403, $this->getJson($uri)->status(), $uri);
        }
    }

    public function test_every_gated_prefix_belongs_to_a_toggleable_module(): void
    {
        $toggleable = file_get_contents(base_path('resources/src/config/modules.js'));
        foreach (array_unique(config('module_gate.gated_api_prefixes')) as $key) {
            $this->assertStringContainsString("key: '{$key}'", $toggleable, $key);
        }
    }
}
