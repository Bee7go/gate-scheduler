<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RegisterApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_via_api(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => 'Jane Doe',
            'email' => 'JANE@EXAMPLE.COM',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Jane Doe')
            ->assertJsonPath('data.email', 'jane@example.com');

        $this->assertDatabaseHas('users', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
        ]);

        $this->assertTrue(Hash::check('Password123', User::firstOrFail()->password));
    }

    public function test_registration_can_be_disabled_by_the_operator(): void
    {
        config(['services.auth.registration_enabled' => false]);

        $this->postJson('/api/v1/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])
            ->assertStatus(404)
            ->assertJson(['code' => 'not_found']);

        $this->assertSame(0, User::count());
    }

    public function test_the_operator_command_creates_an_account_with_a_generated_password(): void
    {
        $this->artisan('app:create-user', ['name' => 'Ops User', 'email' => 'OPS@example.com'])
            ->assertSuccessful();

        $user = User::firstOrFail();
        $this->assertSame('ops@example.com', $user->email);
        $this->assertStringStartsWith('$argon2id$', $user->password);

        // Duplicate emails are refused.
        $this->artisan('app:create-user', ['name' => 'Again', 'email' => 'ops@example.com'])
            ->assertFailed();
    }

    public function test_registration_requires_expected_fields(): void
    {
        $this->postJson('/api/v1/register', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_registration_requires_unique_email(): void
    {
        User::create([
            'name' => 'Existing User',
            'email' => 'existing@example.com',
            'password' => Hash::make('Password123'),
        ]);

        $this->postJson('/api/v1/register', [
            'name' => 'Another User',
            'email' => 'existing@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_registration_requires_password_confirmation(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password999',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_registration_rejects_weak_passwords(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }
}
