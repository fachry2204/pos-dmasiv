<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;

final class HealthController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['application' => 'POS-DMASIV', 'status' => 'ok', 'timestamp' => now()->toISOString()]);
    }
}
