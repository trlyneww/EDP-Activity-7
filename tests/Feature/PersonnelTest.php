<?php

namespace Tests\Feature;

use App\Models\Personnel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonnelTest extends TestCase
{
    use RefreshDatabase;

    public function test_personnel_crud_and_listing(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/personnel', [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'contact_no' => '09182223333',
                'email' => 'marco@example.com',
                'status' => 'active',
            ])
            ->assertSessionHas('success');

        $person = Personnel::where('first_name', 'Marco')->firstOrFail();

        $this->actingAs($user)->get('/personnel')->assertStatus(200);

        $this->actingAs($user)
            ->put("/personnel/{$person->id}", [
                'first_name' => 'Marco',
                'last_name' => 'Diaz',
                'status' => 'inactive',
            ])
            ->assertSessionHas('success');

        $this->assertSame('inactive', $person->fresh()->status);

        $this->actingAs($user)
            ->delete("/personnel/{$person->id}")
            ->assertSessionHas('success');
        $this->assertDatabaseCount('personnel', 0);
    }
}
