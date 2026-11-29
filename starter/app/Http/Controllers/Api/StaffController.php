<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StaffController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('events.manage') || $request->user()->can('users.manage'), 403);
        $staff = User::query()->with('roles:id,name')->orderBy('name')->get(['id', 'name', 'email']);
        return response()->json($staff);
    }
}
