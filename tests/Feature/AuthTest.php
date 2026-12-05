<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_protected_routes(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/backups')->assertRedirect('/login');
        $this->get('/profile')->assertRedirect('/login');
    }

    public function test_user_can_login_with_legacy_pbkdf2_hash_and_gets_rehashed(): void
    {
        $salt = random_bytes(16);
        $hash = hash_pbkdf2('sha256', 'PlantSecret123!', $salt, 100000, 32, true);
        $legacyHash = 'pbkdf2$100000$'.base64_encode($salt).'$'.base64_encode($hash);

        DB::table('users')->insert([
            'id' => 1,
            'username' => 'admin',
            'name' => 'Justin Admin',
            'email' => 'justin123@gmail.com',
            'password' => $legacyHash,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->post('/login', [
            'login' => 'admin',
            'password' => 'PlantSecret123!',
        ]);

        $response->assertRedirect('/');
        $this->assertAuthenticated();

        $user = User::findOrFail(1);
        $this->assertFalse(str_starts_with($user->password, 'pbkdf2$'));
        $this->assertTrue(Hash::check('PlantSecret123!', $user->password));
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::create([
            'username' => 'disabled_user',
            'name' => 'Disabled User',
            'email' => 'disabled@example.com',
            'password' => 'Secret123!',
            'status' => 'inactive',
        ]);

        $this->post('/login', [
            'login' => 'disabled@example.com',
            'password' => 'Secret123!',
        ])->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function test_authenticated_user_can_update_profile_and_logout(): void
    {
        $user = User::create([
            'username' => 'staff1',
            'name' => 'Staff One',
            'email' => 'staff1@example.com',
            'password' => 'OldPass123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->put('/profile', [
                'first_name' => 'Carl',
                'last_name' => 'Tuazon',
                'email' => 'carl@example.com',
                'phone_number' => '09171234567',
                'address' => 'Manila',
            ])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Carl Tuazon',
            'email' => 'carl@example.com',
        ]);

        $this->actingAs($user)
            ->put('/profile/password', [
                'current_password' => 'OldPass123!',
                'password' => 'NewPass123!',
                'password_confirmation' => 'NewPass123!',
            ])
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));

        $this->actingAs($user)
            ->post('/logout')
            ->assertRedirect('/login');
        $this->assertGuest();
    }
}
