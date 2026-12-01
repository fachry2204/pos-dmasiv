<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        // Clean up this user's expired tokens, then issue a token that expires (default 12 hours).
        $user->tokens()->whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
        $expiresAt = now()->addMinutes((int) config('sanctum.expiration', 720));
        $token = $user->createToken($credentials['device_name'] ?? 'pos-dmasiv-web', ['*'], $expiresAt)->plainTextToken;
        return response()->json([
            'token' => $token, 'token_type' => 'Bearer', 'expires_at' => $expiresAt->toISOString(),
            'user' => $user->loadMissing('roles:id,name')->only(['id', 'name', 'username', 'email']),
            'roles' => $user->getRoleNames(), 'permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'user' => $user->only(['id', 'name', 'username', 'email']),
            'roles' => $user->getRoleNames(), 'permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }

    /** A signed-in user changes their own password; every other session of theirs is signed out. */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'max:255', 'confirmed', 'different:current_password'],
        ]);
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['Password saat ini tidak sesuai.']]);
        }
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $currentId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))->delete();
        DB::table('audit_logs')->insert([
            'user_id' => $user->id, 'action' => 'auth.password_changed', 'subject_type' => $user::class, 'subject_id' => $user->id,
            'after_data' => null, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
        ]);
        return response()->json(['message' => 'Password berhasil diubah. Sesi di perangkat lain sudah dikeluarkan.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();
        return response()->json(['message' => 'Berhasil logout.']);
    }
}
