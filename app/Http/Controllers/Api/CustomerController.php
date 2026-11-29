<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\MembershipTier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class CustomerController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage') || $request->user()->can('pos.store') || $request->user()->can('pos.event'), 403);
        $customers = Customer::query()->with('membershipTier:id,name,code,discount_percent')
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.$request->string('search')->toString().'%';
                $query->where(fn ($sub) => $sub->where('name', 'like', $term)
                    ->orWhere('phone', 'like', $term)->orWhere('member_number', 'like', $term)
                    ->orWhere('customer_code', 'like', $term));
            })
            ->when($request->filled('member'), fn ($query) => $query->where('is_member', $request->boolean('member')))
            ->latest('id')->paginate(min(max($request->integer('per_page', 15), 1), 100));
        return response()->json($customers);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'], 'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'], 'address' => ['nullable', 'string'],
            'birth_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string'], 'is_member' => ['sometimes', 'boolean'],
        ]);
        $customer = Customer::query()->create([
            ...$data, 'customer_code' => 'CUS-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
            'is_member' => false, 'is_active' => true,
        ]);
        if ($request->boolean('is_member')) $customer = $this->activateMembership($customer);
        return response()->json($customer->load('membershipTier'), 201);
    }

    public function activateMember(Request $request, Customer $customer): JsonResponse
    {
        abort_unless($request->user()->can('memberships.manage') || $request->user()->can('customers.manage'), 403);
        $data = $request->validate(['membership_tier_id' => ['nullable', 'integer', 'exists:membership_tiers,id']]);
        if ($customer->is_member) return response()->json($customer->load('membershipTier'));
        $tier = isset($data['membership_tier_id'])
            ? MembershipTier::query()->where('is_active', true)->findOrFail($data['membership_tier_id'])
            : MembershipTier::query()->where('is_active', true)->orderBy('minimum_points')->first();
        if (! $tier) return response()->json(['message' => 'Belum ada tier membership aktif.'], 422);
        $customer->update([
            'is_member' => true, 'member_number' => 'MBR-'.Str::upper(Str::random(8)),
            'membership_tier_id' => $tier->id, 'joined_at' => now()->toDateString(),
        ]);
        return response()->json($customer->fresh()->load('membershipTier'));
    }

    public function tiers(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage') || $request->user()->can('pos.store') || $request->user()->can('pos.event'), 403);
        return response()->json(MembershipTier::query()->where('is_active', true)->orderBy('minimum_points')->get());
    }

    private function activateMembership(Customer $customer): Customer
    {
        $tier = MembershipTier::query()->where('is_active', true)->orderBy('minimum_points')->first();
        if (! $tier) return $customer;
        $customer->update([
            'is_member' => true, 'member_number' => 'MBR-'.Str::upper(Str::random(8)),
            'membership_tier_id' => $tier->id, 'joined_at' => now()->toDateString(),
        ]);
        return $customer->fresh();
    }
}
