<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

final class UserController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('users.manage'), 403);
        return response()->json(User::query()->with('roles:id,name')->orderBy('name')->get(['id', 'name', 'username', 'email', 'is_active']));
    }

    public function roles(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('users.manage'), 403);
        return response()->json(Role::query()->orderBy('name')->pluck('name'));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('users.manage'), 403);
        $request->merge(['username' => strtolower(trim((string) $request->input('username')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', 'unique:users,username'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10', 'max:255'], 'role' => ['required', 'string', Rule::exists('roles', 'name')],
        ]);
        $user = DB::transaction(function () use ($data, $request): User {
            $user = User::query()->create(['name' => $data['name'], 'username' => $data['username'], 'email' => $data['email'], 'password' => $data['password'], 'is_active' => true]);
            $user->syncRoles([$data['role']]);
            $this->audit($request, 'user.created', $user, ['email' => $user->email, 'role' => $data['role']]);
            return $user;
        });
        return response()->json($user->load('roles:id,name')->only(['id', 'name', 'username', 'email', 'is_active', 'roles']), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->can('users.manage'), 403);
        if ($request->filled('username')) $request->merge(['username' => strtolower(trim((string) $request->input('username')))]);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'username' => ['sometimes', 'required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['sometimes', 'nullable', 'string', 'min:10', 'max:255'],
            'role' => ['sometimes', 'required', 'string', Rule::exists('roles', 'name')],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $actor = $request->user();
        $newRole = $data['role'] ?? $user->getRoleNames()->first();
        $willLoseAccess = (isset($data['is_active']) && ! $data['is_active']) || $newRole !== 'Owner';
        if ($user->id === $actor->id && $willLoseAccess && $user->hasRole('Owner')) {
            throw ValidationException::withMessages(['role' => 'Owner tidak dapat menonaktifkan atau menurunkan role akunnya sendiri.']);
        }
        if ($user->hasRole('Owner') && $willLoseAccess && $this->activeOwnerCount() <= 1) {
            throw ValidationException::withMessages(['role' => 'Harus ada minimal satu Owner aktif.']);
        }

        DB::transaction(function () use ($data, $user, $request, $newRole): void {
            $fields = array_intersect_key($data, array_flip(['name', 'username', 'email', 'is_active']));
            if (! empty($data['password'])) $fields['password'] = $data['password'];
            $user->update($fields);
            if (isset($data['role'])) $user->syncRoles([$newRole]);
            // Deactivated users and users whose password was reset are signed out everywhere.
            if ((isset($data['is_active']) && ! $data['is_active']) || ! empty($data['password'])) $user->tokens()->delete();
            $this->audit($request, 'user.updated', $user, [
                'changed' => array_keys(array_diff_key($data, ['password' => true])), 'password_changed' => ! empty($data['password']),
                'role' => $newRole, 'is_active' => $user->is_active,
            ]);
        });
        return response()->json($user->refresh()->load('roles:id,name')->only(['id', 'name', 'username', 'email', 'is_active', 'roles']));
    }

    private function activeOwnerCount(): int
    {
        return User::query()->where('is_active', true)->whereHas('roles', fn ($q) => $q->where('name', 'Owner'))->count();
    }

    private function audit(Request $request, string $action, User $subject, array $after): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $request->user()->id, 'action' => $action, 'subject_type' => User::class, 'subject_id' => $subject->id,
            'after_data' => json_encode($after), 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
        ]);
    }
}
