<?php

namespace App\Http\Controllers;

use App\Services\MerchantDashboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function show(Request $request, MerchantDashboard $dashboard): JsonResponse
    {
        return response()->json($dashboard->get($this->merchant($request)));
    }
}
