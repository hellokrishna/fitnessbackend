<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicEndpointsTest extends TestCase
{
    use RefreshDatabase;

    /** A late reply from these must never replace a signed-in session cookie. */
    public function test_public_endpoints_used_by_the_sign_in_page_set_no_cookies(): void
    {
        foreach (['auth/providers', 'public/settings', 'public/legal/terms'] as $path) {
            $response = $this->getJson("/api/v1/$path", ['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/login']);
            $response->assertOk();
            $this->assertSame([], $response->headers->getCookies(), $path);
        }
    }
}
