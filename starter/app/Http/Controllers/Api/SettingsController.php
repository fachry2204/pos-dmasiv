<?php

namespace App\Http\Controllers\Api;

use App\Services\StoreSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SettingsController
{
    public function show(Request $request, StoreSettingsService $settings): JsonResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        return response()->json($settings->all());
    }

    /** Store profile printed on receipts; readable by any signed-in cashier. */
    public function storeProfile(Request $request, StoreSettingsService $settings): JsonResponse
    {
        $all = $settings->all();
        return response()->json(['store_name' => $all['store_name'], 'store_address' => $all['store_address'], 'store_phone' => $all['store_phone'], 'receipt_footer' => $all['receipt_footer'], 'points_redeem_rate' => (int) $all['points_redeem_rate']]);
    }

    public function update(Request $request, StoreSettingsService $settings): JsonResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $data = $request->validate([
            'store_name' => ['sometimes', 'required', 'string', 'max:120'],
            'store_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'store_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tax_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'points_redeem_rate' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
        ]);
        DB::transaction(function () use ($data, $settings, $request): void {
            $before = $settings->all();
            foreach ($data as $key => $value) {
                $settings->put($key, (string) ($value ?? ''));
            }
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id, 'action' => 'settings.updated', 'subject_type' => 'store_settings', 'subject_id' => null,
                'before_data' => json_encode(array_intersect_key($before, $data)), 'after_data' => json_encode($data),
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
            ]);
        });
        return response()->json($settings->all());
    }
}
