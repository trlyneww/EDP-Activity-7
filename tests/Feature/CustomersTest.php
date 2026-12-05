<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomersTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_crud_history_and_csv_export(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->post('/customers', [
                'first_name' => 'Elena',
                'last_name' => 'Santos',
                'contact_no' => '09170001111',
                'address' => 'Quezon City',
                'lead_status' => 'new',
            ])
            ->assertSessionHas('success');

        $customer = Customer::where('first_name', 'Elena')->firstOrFail();

        $this->actingAs($user)->get('/customers')->assertStatus(200);
        $this->actingAs($user)->getJson("/customers/{$customer->id}")->assertStatus(200)->assertJsonPath('customer.id', $customer->id);

        $this->actingAs($user)
            ->get('/customers/export/csv')
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->assertDatabaseHas('export_history', [
            'report_type' => 'Customer Report',
            'exported_by_user_id' => $user->id,
        ]);
    }
}
