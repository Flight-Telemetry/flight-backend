<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\JsonResponse;

class FlightController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            $url = config('telemetry.api_url');
            $response = Http::timeout(10)->get($url);

            if (!$response->successful()) {
                return response()->json([
                    'error' => 'Failed to fetch flights',
                    'status' => $response->status(),
                ], $response->status());
            }

            $flights = $response->json();
            
            $flights = array_map(function ($flight) {
                if (isset($flight['id'])) {
                    $flight['id'] = (int)$flight['id'];
                }
                if (isset($flight['telemetryPort'])) {
                    $flight['telemetryPort'] = (int)$flight['telemetryPort'];
                }
                return $flight;
            }, $flights);

            return response()->json($flights);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Error fetching flights',
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
