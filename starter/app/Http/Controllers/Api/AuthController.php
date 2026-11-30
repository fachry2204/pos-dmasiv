<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AuthController
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'username' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'email' => ['required_without:username', 'nullable', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        // Username is the sign-in name; the email is still accepted so existing accounts keep working.
        $identifier = strtolower(trim((string) ($credentials['username'] ?? $credentials['email'])));
        $user = User::query()->where('username', $identifier)->orWhere('email', $identifier)->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['username' => ['Username atau password tidak sesuai.']]);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['username' => ['Akun ini nonaktif. Hubungi Owner.']]);
        }
        $token = $user->createToken($credentials['device_name'] ?? 'pos-dmasiv-web')->plainTextToken;
        return response()->json([
            'token' => $token, 'token_type' => 'Bearer',
            'user' => $user->loadMissing('roles:id,name')->only(['id', 'name', 'username', 'email']),
            'roles' => $user->getRoleNames(), 'permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'user' => $user->only(['id', 'name', 'email']),
            'roles' => $user->getRoleNames(), 'permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();
        return response()->json(['message' => 'Berhasil logout.']);
    }
}
