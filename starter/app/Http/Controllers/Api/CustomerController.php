<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\MembershipTier;
use App\Models\Promotion;
use App\Models\Voucher;
use App\Services\StoreSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class CustomerController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage') || $request->user()->can('pos.store') || $request->user()->can('pos.event'), 403);
        // Cashiers/sales who only look customers up at the till see names and member numbers, not contact details.
        $manage = $request->user()->can('customers.manage');
        $customers = Customer::query()->with('membershipTier:id,name,code,discount_percent')
            ->when($request->filled('search'), fn ($query) => \App\Support\WordSearch::apply($query, $request->string('search')->toString(), function ($q, $like) use ($manage) {
                $q->where('name', 'like', $like)->orWhere('member_number', 'like', $like)->orWhere('customer_code', 'like', $like);
                if ($manage) $q->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like);
            }))
            ->when($request->filled('member'), fn ($query) => $query->where('is_member', $request->boolean('member')))
            ->latest('id')->paginate(min(max($request->integer('per_page', 15), 1), 500));
        if (! $manage) {
            $customers->getCollection()->transform(fn ($customer) => $customer->makeHidden(['phone', 'email', 'address', 'birth_date', 'notes']));
        }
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

    public function update(Request $request, Customer $customer): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage'), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:180'], 'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'], 'address' => ['sometimes', 'nullable', 'string'],
            'birth_date' => ['sometimes', 'nullable', 'date'], 'notes' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $customer->update($data);
        return response()->json($customer->fresh()->load('membershipTier'));
    }

    /**
     * Turns member points into a single-use fixed-value voucher for this customer.
     * Points are deducted immediately and recorded in the ledger.
     */
    public function redeemPoints(Request $request, Customer $customer, StoreSettingsService $settings): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage') || $request->user()->can('pos.store'), 403);
        $data = $request->validate(['points' => ['required', 'integer', 'min:1']]);
        if (! $customer->is_member || ! $customer->is_active) {
            throw ValidationException::withMessages(['points' => 'Hanya member aktif yang dapat menukar poin.']);
        }
        $rate = (int) $settings->get('points_redeem_rate');
        if ($rate < 1) {
            throw ValidationException::withMessages(['points' => 'Nilai tukar poin belum diatur di Pengaturan.']);
        }
        return DB::transaction(function () use ($customer, $data, $rate, $request): JsonResponse {
            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            if ($locked->points_balance < $data['points']) {
                throw ValidationException::withMessages(['points' => 'Poin member tidak mencukupi.']);
            }
            $amount = $data['points'] * $rate;
            $expires = now()->addDays(30);
            $promotion = Promotion::query()->create([
                'code' => 'PTS-'.Str::upper(Str::random(8)), 'name' => 'Tukar poin '.$locked->customer_code,
                'discount_type' => 'fixed', 'applies_to' => 'order', 'discount_value' => $amount, 'minimum_purchase' => 0,
                'ends_at' => $expires, 'usage_limit' => 1, 'stackable' => false, 'is_active' => true,
                'terms' => 'Voucher hasil tukar '.$data['points'].' poin. Berlaku 30 hari untuk pelanggan ini.',
            ]);
            $voucher = Voucher::query()->create([
                'code' => 'VCH-'.Str::upper(Str::random(8)), 'promotion_id' => $promotion->id, 'customer_id' => $locked->id,
                'usage_limit' => 1, 'expires_at' => $expires, 'is_active' => true,
            ]);
            $locked->update(['points_balance' => $locked->points_balance - $data['points']]);
            DB::table('customer_points_ledger')->insert([
                'customer_id' => $locked->id, 'points_change' => -$data['points'], 'balance_after' => $locked->points_balance,
                'reason' => 'Tukar poin menjadi voucher '.$voucher->code, 'reference_number' => $voucher->code,
                'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            return response()->json(['voucher_code' => $voucher->code, 'amount' => $amount, 'points_used' => $data['points'], 'points_balance' => $locked->points_balance, 'expires_at' => $expires->toISOString()], 201);
        });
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

    public function destroy(Request $request, Customer $customer): JsonResponse
    {
        abort_unless($request->user()->can('customers.manage'), 403);
        SafeDelete::guard('Pelanggan', [
            'penjualan' => SafeDelete::count('sales', 'customer_id', $customer->id),
            'riwayat poin' => SafeDelete::count('customer_points_ledger', 'customer_id', $customer->id),
            'voucher' => SafeDelete::count('vouchers', 'customer_id', $customer->id),
        ]);
        SafeDelete::audit($request, 'customer.deleted', Customer::class, $customer->id, ['customer_code' => $customer->customer_code, 'name' => $customer->name]);
        $customer->delete();
        return response()->json(['message' => 'Pelanggan dihapus.']);
    }
}
