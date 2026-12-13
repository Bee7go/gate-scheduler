<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BearerRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function login(): string
    {
        $this->postJson('/api/v1/register', [
            'name' => 'Limit Tester',
            'email' => 'limits@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertStatus(201);

        return $this->postJson('/api/v1/login', [
            'email' => 'limits@example.com',
            'password' => 'Password123',
        ])->json('data.access_token');
    }

    public function test_key_management_is_rate_limited_per_user(): void
    {
        config(['services.auth.bearer_rate_limit_per_minute' => 2]);

        $token = $this->login();
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/api-keys', $headers)->assertOk();
        $this->getJson('/api/v1/api-keys', $headers)
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->getJson('/api/v1/api-keys', $headers)
            ->assertStatus(429)
            ->assertJson(['code' => 'rate_limited'])
            ->assertHeader('Retry-After');
    }
}
