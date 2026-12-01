<?php

namespace App\Http\Controllers\Api;

use App\Models\Promotion;
use Illuminate\Http\JsonResponse;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PromotionController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage') || $request->user()->can('pos.store') || $request->user()->can('pos.event'), 403);
        return response()->json(Promotion::query()->with('membershipTier:id,name,code')
            ->when(! $request->user()->can('promotions.manage'), fn ($query) => $query->where('is_active', true))
            ->latest('id')->paginate(min(max($request->integer('per_page', 20), 1), 100)));
    }

    public function update(Request $request, Promotion $promotion): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage'), 403);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:180'], 'is_active' => ['sometimes', 'boolean'],
            'minimum_purchase' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'], 'maximum_discount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'starts_at' => ['sometimes', 'nullable', 'date'], 'ends_at' => ['sometimes', 'nullable', 'date'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1'], 'terms' => ['sometimes', 'nullable', 'string'],
        ]);
        if (isset($data['starts_at'], $data['ends_at']) && $data['ends_at'] && $data['starts_at'] && $data['ends_at'] <= $data['starts_at']) {
            throw ValidationException::withMessages(['ends_at' => 'Tanggal berakhir harus setelah tanggal mulai.']);
        }
        $promotion->update($data);
        return response()->json($promotion->fresh('membershipTier'));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage'), 403);
        if ($request->filled('code')) $request->merge(['code' => Str::upper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:50', 'unique:promotions,code'], 'name' => ['required', 'string', 'max:180'],
            'discount_type' => ['required', 'in:percent,fixed'], 'applies_to' => ['required', 'in:order,product,category'],
            'discount_value' => ['required', 'numeric', 'gt:0', 'max:999999999999', function ($attribute, $value, $fail) use ($request) { if ($request->input('discount_type') === 'percent' && (float) $value > 100) $fail('Diskon persen tidak boleh lebih dari 100.'); }], 'minimum_purchase' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'maximum_discount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'], 'membership_tier_id' => ['nullable', 'integer', 'exists:membership_tiers,id'],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'usage_limit' => ['nullable', 'integer', 'min:1'], 'stackable' => ['sometimes', 'boolean'], 'terms' => ['nullable', 'string'],
            'product_ids' => ['nullable', 'array'], 'product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
            'category_ids' => ['nullable', 'array'], 'category_ids.*' => ['integer', 'distinct', 'exists:categories,id'],
        ]);
        $promotion = DB::transaction(function () use ($data): Promotion {
            $promotion = Promotion::query()->create([
                'code' => Str::upper($data['code'] ?? 'PROMO-'.Str::random(6)), 'name' => $data['name'],
                'discount_type' => $data['discount_type'], 'applies_to' => $data['applies_to'],
                'discount_value' => $data['discount_value'], 'minimum_purchase' => $data['minimum_purchase'] ?? 0,
                'maximum_discount' => $data['maximum_discount'] ?? null, 'membership_tier_id' => $data['membership_tier_id'] ?? null,
                'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null,
                'usage_limit' => $data['usage_limit'] ?? null, 'stackable' => $data['stackable'] ?? false,
                'is_active' => true, 'terms' => $data['terms'] ?? null,
            ]);
            foreach ($data['product_ids'] ?? [] as $productId) {
                DB::table('promotion_products')->insert(['promotion_id' => $promotion->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($data['category_ids'] ?? [] as $categoryId) {
                DB::table('promotion_products')->insert(['promotion_id' => $promotion->id, 'category_id' => $categoryId, 'created_at' => now(), 'updated_at' => now()]);
            }
            return $promotion;
        });
        return response()->json($promotion->fresh('membershipTier'), 201);
    }

    public function destroy(Request $request, Promotion $promotion): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage'), 403);
        SafeDelete::guard('Promosi', [
            'transaksi' => (int) $promotion->usage_count + ($promotion->code ? SafeDelete::count('sales', 'promotion_code', $promotion->code) : 0),
            'voucher' => SafeDelete::count('vouchers', 'promotion_id', $promotion->id),
        ]);
        SafeDelete::audit($request, 'promotion.deleted', Promotion::class, $promotion->id, ['code' => $promotion->code, 'name' => $promotion->name]);
        $promotion->delete();
        return response()->json(['message' => 'Promosi dihapus.']);
    }
}
