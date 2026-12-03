<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** API messages follow the UI language sent in X-Locale (they were always English). */
class ApiLocaleTest extends TestCase
{
    public function test_validation_messages_follow_x_locale(): void
    {
        $ar = $this->postJson('/api/password/create', [], ['X-Locale' => 'ar'])->assertStatus(422);
        $this->assertStringContainsString('مطلوب', json_encode($ar->json('errors'), JSON_UNESCAPED_UNICODE));

        $en = $this->postJson('/api/password/create', [])->assertStatus(422);
        $this->assertStringContainsString('required', json_encode($en->json('errors')));
    }

    public function test_unknown_locale_is_ignored(): void
    {
        $res = $this->postJson('/api/password/create', [], ['X-Locale' => 'xx'])->assertStatus(422);
        $this->assertStringContainsString('required', json_encode($res->json('errors')));
    }
}
