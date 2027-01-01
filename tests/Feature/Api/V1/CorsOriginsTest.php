<?php

namespace Tests\Feature\Api\V1;

use Tests\TestCase;

class CorsOriginsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cors.allowed_origins' => [
            'https://mew.hazdevelop.com',
            'https://portable-olivedrab-rook-01.hostingersite.com',
        ]]);
    }

    public function test_both_frontend_origins_are_accepted(): void
    {
        $this->withHeader('Origin', 'https://mew.hazdevelop.com')
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertHeader('Access-Control-Allow-Origin', 'https://mew.hazdevelop.com');

        $this->withHeader('Origin', 'https://portable-olivedrab-rook-01.hostingersite.com')
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertHeader('Access-Control-Allow-Origin', 'https://portable-olivedrab-rook-01.hostingersite.com');
    }

    public function test_unlisted_origin_is_not_accepted(): void
    {
        $response = $this->withHeader('Origin', 'https://evil.example.com')
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();

        $this->assertNotSame('https://evil.example.com', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
