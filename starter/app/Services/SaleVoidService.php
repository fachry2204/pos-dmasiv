<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Event;
use App\Models\Location;
use App\Models\Promotion;
use App\Models\Sale;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fully reverses a completed sale: stock goes back to the sale location,
 * earned member points are withdrawn and promotion/voucher usage is released.
 */
final class SaleVoidService
{
    public function void(Sale $sale, User $actor, User $approver, string $reason): Sale
    {
        return DB::transaction(function () use ($sale, $actor, $approver, $reason): Sale {
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'void') {
                throw ValidationException::withMessages(['status' => 'Transaksi ini sudah dibatalkan sebelumnya.']);
            }
            if ($locked->status !== 'completed') {
                throw ValidationException::withMessages(['status' => 'Hanya transaksi selesai yang dapat dibatalkan.']);
            }

            if ($locked->event_id) {
                $event = Event::query()->whereKey($locked->event_id)->lockForUpdate()->first();
                if (! $event || $event->status !== 'active') {
                    throw ValidationException::withMessages(['status' => 'Transaksi event hanya dapat dibatalkan selama event masih aktif.']);
                }
            }
            $location = Location::query()->whereKey($locked->location_id)->firstOrFail();
            if (! $location->is_active) {
                throw ValidationException::withMessages(['status' => 'Lokasi transaksi sudah tidak aktif.']);
            }

            $items = $locked->items()->orderBy('product_id')->get();
            $quantities = $items->groupBy('product_id')->map(fn ($lines) => (int) $lines->sum('quantity'));
            foreach ($quantities->keys() as $productId) {
                DB::table('stock_balances')->insertOrIgnore([
                    'product_id' => $productId, 'location_id' => $location->id,
                    'quantity' => 0, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $balances = DB::table('stock_balances')->where('location_id', $location->id)
                ->whereIn('product_id', $quantities->keys()->all())->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            foreach ($quantities as $productId => $quantity) {
                DB::table('stock_balances')->where('id', $balances->get($productId)->id)->increment('quantity', $quantity);
                DB::table('stock_movements')->insert([
                    'product_id' => $productId, 'location_id' => $location->id, 'movement_type' => 'sale_void',
                    'quantity' => $quantity, 'reference_type' => 'sale_void', 'reference_number' => $locked->sale_number,
                    'notes' => $reason, 'created_by' => $actor->id, 'created_at' => now(),
                ]);
            }

            $pointsWithdrawn = 0;
            if ($locked->customer_id && $locked->points_earned > 0) {
                $customer = Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->first();
                if ($customer) {
                    // Points already redeemed elsewhere cannot go below zero.
                    $pointsWithdrawn = min((int) $customer->points_balance, (int) $locked->points_earned);
                    $customer->update(['points_balance' => (int) $customer->points_balance - $pointsWithdrawn]);
                    DB::table('customer_points_ledger')->insert([
                        'customer_id' => $customer->id, 'points_change' => -$pointsWithdrawn,
                        'balance_after' => $customer->points_balance, 'reason' => 'Pembatalan transaksi '.$locked->sale_number,
                        'reference_number' => $locked->sale_number, 'created_by' => $actor->id, 'created_at' => now(),
                    ]);
                }
            }

            if ($locked->voucher_code) {
                Voucher::query()->where('code', $locked->voucher_code)->where('usage_count', '>', 0)->decrement('usage_count');
            }
            if ($locked->promotion_code) {
                Promotion::query()->where('code', $locked->promotion_code)->where('usage_count', '>', 0)->decrement('usage_count');
            }

            $locked->update([
                'status' => 'void', 'voided_at' => now(), 'voided_by' => $actor->id,
                'void_approved_by' => $approver->id, 'void_reason' => $reason,
            ]);
            DB::table('audit_logs')->insert([
                'user_id' => $actor->id, 'action' => 'sale.voided', 'subject_type' => Sale::class, 'subject_id' => $locked->id,
                'before_data' => json_encode(['status' => 'completed', 'grand_total' => $locked->grand_total]),
                'after_data' => json_encode([
                    'status' => 'void', 'sale_number' => $locked->sale_number, 'reason' => $reason,
                    'approved_by' => $approver->id, 'points_withdrawn' => $pointsWithdrawn,
                ]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);

            return $locked->fresh(['items', 'payments', 'customer.membershipTier', 'event', 'location', 'cashier', 'salesPerson', 'voidedBy', 'voidApprover']);
        }, 3);
    }
}
