<?php

namespace Tests\Feature;

use App\Models\ExportHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_index_generate_and_download_blob(): void
    {
        $user = User::create([
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'Secret123!',
            'status' => 'active',
        ]);

        $this->actingAs($user)->get('/reports')->assertStatus(200);

        $this->actingAs($user)
            ->post('/reports/export', ['report_type' => 'Sales Transactions Report'])
            ->assertSessionHas('success');

        $export = ExportHistory::firstOrFail();

        $this->actingAs($user)
            ->get("/reports/exports/{$export->id}/download")
            ->assertStatus(200)
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }
}
