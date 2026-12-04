<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_successfully(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name'                  => 'Hazem Khairat',
            'email'                 => 'hazem@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'hazem@example.com',
        ]);
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::factory()->create([
            'email'    => 'user@example.com',
            'password' => bcrypt('Password123!'),
        ]);

        $response = $this->postJson('/api/v1/login', [
            'email'    => 'user@example.com',
            'password' => 'Password123!',
        ]);

        $response->assertStatus(200);
    }

    public function test_regular_user_receives_403_forbidden_on_admin_routes(): void
    {
        $regularUser = User::factory()->create([
            'role' => 'customer', 
        ]);

        Sanctum::actingAs($regularUser);

        $response = $this->postJson('/api/v1/categories', [
            'name' => 'Unauthorized Category',
        ]);

        $response->assertStatus(403);
    }

    public function test_admin_user_can_access_admin_routes(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin', 
        ]);

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/categories', [
            'name' => 'Electronics',
        ]);

        $response->assertSuccessful();

        $this->assertDatabaseHas('categories', [
            'name' => 'Electronics',
        ]);
    }
}