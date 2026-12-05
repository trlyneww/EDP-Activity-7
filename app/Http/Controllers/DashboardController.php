<?php

namespace App\Http\Controllers;

use App\Services\DashboardService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardService $dashboard): Response
    {
        $status = $request->query('status');

        return Inertia::render('Dashboard', [
            'analytics' => $dashboard->getAnalytics(is_string($status) ? $status : null),
        ]);
    }
}
