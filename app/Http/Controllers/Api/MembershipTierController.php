<?php

namespace App\Http\Controllers\Api;

use App\Models\MembershipTier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class MembershipTierController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('memberships.manage') || $request->user()->can('customers.manage'), 403);
        return response()->json(MembershipTier::query()->withCount('customers')->orderBy('minimum_points')->get());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('memberships.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:membership_tiers,name'],
            'code' => ['required', 'string', 'max:30', 'alpha_dash', 'unique:membership_tiers,code'],
            'minimum_points' => ['required', 'integer', 'min:0'], 'discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'can_earn_points' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        return response()->json(MembershipTier::query()->create($data), 201);
    }

    public function update(Request $request, MembershipTier $tier): JsonResponse
    {
        abort_unless($request->user()->can('memberships.manage'), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('membership_tiers', 'name')->ignore($tier->id)],
            'code' => ['sometimes', 'required', 'string', 'max:30', 'alpha_dash', Rule::unique('membership_tiers', 'code')->ignore($tier->id)],
            'minimum_points' => ['sometimes', 'required', 'integer', 'min:0'], 'discount_percent' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'can_earn_points' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        $tier->update($data);
        return response()->json($tier->refresh());
    }
}
