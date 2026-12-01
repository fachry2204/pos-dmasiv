<?php

namespace App\Http\Controllers\Api;

use App\Models\Voucher;
use Illuminate\Http\JsonResponse;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class VoucherController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage'), 403);
        return response()->json(Voucher::query()->with(['promotion:id,code,name,discount_type,discount_value', 'customer:id,name,phone'])->latest('id')->paginate(30));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage'), 403);
        if ($request->filled('code')) $request->merge(['code' => Str::upper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:60', 'unique:vouchers,code'],
            'promotion_id' => ['required', 'integer', 'exists:promotions,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $voucher = Voucher::query()->create([...$data, 'code' => Str::upper($data['code'] ?? 'VCH-'.Str::random(8)), 'is_active' => true]);
        return response()->json($voucher->load(['promotion', 'customer']), 201);
    }

    public function destroy(Request $request, Voucher $voucher): JsonResponse
    {
        abort_unless($request->user()->can('promotions.manage'), 403);
        SafeDelete::guard('Voucher', ['transaksi' => (int) $voucher->usage_count + SafeDelete::count('sales', 'voucher_code', $voucher->code)]);
        SafeDelete::audit($request, 'voucher.deleted', Voucher::class, $voucher->id, ['code' => $voucher->code]);
        $voucher->delete();
        return response()->json(['message' => 'Voucher dihapus.']);
    }
}
