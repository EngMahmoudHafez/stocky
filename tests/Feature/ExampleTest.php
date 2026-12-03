<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The admin is never served to a guest: the home page and the admin SPA
     * both send an anonymous visitor away (to login, or to setup on a fresh
     * install) instead of rendering.
     */
    public function test_guest_is_sent_away_from_the_admin(): void
    {
        $this->get('/')->assertRedirect();
        $this->get('/next/dashboard')->assertRedirect();
    }
}
