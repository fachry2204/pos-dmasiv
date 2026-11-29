<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Location;
use App\Models\MembershipTier;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Sale;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaleCheckoutService
{
    public function checkout(User $cashier, array $data, ?array $offlineContext = null): Sale
    {
        $fingerprint = $this->requestFingerprint($data, $offlineContext);
        try {
            return DB::transaction(function () use ($cashier, $data, $fingerprint, $offlineContext): Sale {
                $existing = Sale::query()->where('idempotency_key', $data['idempotency_key'])
                    ->with(['items', 'payments', 'customer', 'event'])->first();
                if ($existing) {
                    if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'Kunci transaksi ini sudah dipakai untuk isi transaksi yang berbeda.']);
                    }
                    return $existing;
                }

                $channel = $data['channel'];
                $event = null;
                $salesPersonId = null;
                if ($channel === 'event') {
                    if (empty($data['event_id'])) throw ValidationException::withMessages(['event_id' => 'Pilih event untuk transaksi lapangan.']);
                    $event = Event::query()->whereKey($data['event_id'])->lockForUpdate()->firstOrFail();
                    if ($event->status !== 'active') throw ValidationException::withMessages(['event_id' => 'Event belum aktif atau sudah ditutup.']);
                    if (! $cashier->can('events.manage') && ! EventAssignment::query()->where('event_id', $event->id)->where('user_id', $cashier->id)->exists()) {
                        throw ValidationException::withMessages(['event_id' => 'Akun ini tidak ditugaskan pada event tersebut.']);
                    }
                    $salesPersonId = (int) ($data['sales_person_id'] ?? $cashier->id);
                    $assignmentExists = EventAssignment::query()->where('event_id', $event->id)->where('user_id', $salesPersonId)->exists();
                    if (! $assignmentExists) throw ValidationException::withMessages(['sales_person_id' => 'Sales belum ditugaskan pada event ini.']);
                    $location = Location::query()->whereKey($event->location_id)->firstOrFail();
                } else {
                    $location = Location::query()->where('type', 'main_store')->where('is_active', true)->firstOrFail();
                }

                if ($offlineContext && ((int) $location->id !== (int) $offlineContext['location_id']
                    || (int) ($event?->id ?? 0) !== (int) ($offlineContext['event_id'] ?? 0))) {
                    throw ValidationException::withMessages(['offline_grant' => 'Lokasi atau event transaksi tidak sesuai dengan offline grant perangkat.']);
                }

                if ($offlineContext && (! empty($data['customer_id']) || ! empty($data['promotion_code']) || ! empty($data['voucher_code']))) {
                    throw ValidationException::withMessages(['offline_grant' => 'Transaksi offline tahap ini hanya mendukung tunai tanpa membership, promosi, atau voucher.']);
                }
                if ($offlineContext && collect($data['payments'])->contains(fn ($payment) => $payment['method'] !== 'cash')) {
                    throw ValidationException::withMessages(['payments' => 'Transaksi offline hanya mendukung pembayaran tunai.']);
                }

                $requestedItems = collect($data['items'])->map(fn ($item) => [
                    'product_id' => (int) $item['product_id'],
                    'quantity' => (int) $item['quantity'],
                    'unit_price' => isset($item['unit_price']) ? (float) $item['unit_price'] : null,
                ])->sortBy('product_id')->values();
                $productIds = $requestedItems->pluck('product_id')->all();
                $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                if ($products->count() !== count(array_unique($productIds))) {
                    throw ValidationException::withMessages(['items' => 'Ada produk yang tidak ditemukan.']);
                }
                if ($offlineContext) {
                    foreach ($requestedItems as $requested) {
                        $product = $products->get($requested['product_id']);
                        $expectedPrice = $channel === 'event' && $product->event_price !== null
                            ? (float) $product->event_price
                            : (float) $product->selling_price;
                        if ($requested['unit_price'] === null || $this->toCents($requested['unit_price']) !== $this->toCents($expectedPrice)) {
                            throw ValidationException::withMessages(['items' => 'Harga produk '.$product->name.' berubah sejak grant offline diterbitkan. Transaksi perlu ditinjau Admin.']);
                        }
                    }
                }

                $lines = [];
                $subtotalCents = 0;
                foreach ($requestedItems as $requested) {
                    $product = $products->get($requested['product_id']);
                    if (! $product || ! $product->is_active) throw ValidationException::withMessages(['items' => 'Produk tidak aktif atau tidak tersedia.']);
                    $unitPrice = $channel === 'event' && $product->event_price !== null
                        ? (float) $product->event_price : (float) $product->selling_price;
                    $lineSubtotalCents = $this->toCents($unitPrice) * $requested['quantity'];
                    $subtotalCents += $lineSubtotalCents;
                    $lines[] = [
                        'product' => $product, 'quantity' => $requested['quantity'],
                        'unit_price_cents' => $this->toCents($unitPrice),
                        'unit_cost_cents' => $this->toCents((float) $product->cost_price),
                        'line_subtotal_cents' => $lineSubtotalCents,
                    ];
                }

                $customer = null;
                $tier = null;
                if (! empty($data['customer_id'])) {
                    $customer = Customer::query()->whereKey($data['customer_id'])->lockForUpdate()->firstOrFail();
                    if (! $customer->is_active) throw ValidationException::withMessages(['customer_id' => 'Pelanggan ini tidak aktif.']);
                    if ($customer->is_member && $customer->membership_tier_id) {
                        $tier = MembershipTier::query()->whereKey($customer->membership_tier_id)->first();
                    }
                }
                $membershipDiscountCents = 0;
                if ($customer?->is_member && $tier?->is_active) {
                    $membershipDiscountCents = (int) round($subtotalCents * ((float) $tier->discount_percent / 100));
                }

                $promotion = null;
                $voucher = null;
                if (! empty($data['voucher_code'])) {
                    $voucher = Voucher::query()->where('code', Str::upper(trim($data['voucher_code'])))->lockForUpdate()->first();
                    if (! $voucher || ! $voucher->is_active ||
                        ($voucher->expires_at && $voucher->expires_at->isPast()) ||
                        ($voucher->usage_limit !== null && $voucher->usage_count >= $voucher->usage_limit) ||
                        ($voucher->customer_id !== null && $voucher->customer_id !== $customer?->id)) {
                        throw ValidationException::withMessages(['voucher_code' => 'Voucher tidak berlaku untuk transaksi ini.']);
                    }
                    $promotion = Promotion::query()->whereKey($voucher->promotion_id)->lockForUpdate()->firstOrFail();
                } elseif (! empty($data['promotion_code'])) {
                    $promotion = Promotion::query()->where('code', Str::upper(trim($data['promotion_code'])))->lockForUpdate()->first();
                }

                $promotionDiscountCents = 0;
                $promotionEligibleIds = array_map(fn ($line) => $line['product']->id, $lines);
                if ($promotion) {
                    if (! $this->promotionIsValid($promotion, $subtotalCents, $tier?->id)) {
                        throw ValidationException::withMessages(['promotion_code' => 'Promosi tidak aktif, belum berlaku, melewati batas pemakaian, atau tidak memenuhi syarat.']);
                    }
                    $promotionDiscountCents = $this->calculatePromotionDiscount($promotion, $lines, $subtotalCents);
                    $promotionEligibleIds = $this->promotionEligibleProductIds($promotion, $lines);
                    if ($promotionDiscountCents < 1) throw ValidationException::withMessages(['promotion_code' => 'Promosi tidak berlaku untuk produk pada keranjang ini.']);
                }

                if ($promotion && ! $promotion->stackable) {
                    if ($promotionDiscountCents <= $membershipDiscountCents) {
                        $promotionDiscountCents = 0;
                        $promotion = null;
                        $voucher = null;
                    } else {
                        $membershipDiscountCents = 0;
                    }
                }

                // Apply member benefit first, then apply a stackable promotion only
                // against the remaining value of eligible lines.
                $allProductIds = array_map(fn ($line) => $line['product']->id, $lines);
                $lineDiscounts = $this->allocateDiscount($lines, $membershipDiscountCents, $allProductIds);
                if ($promotionDiscountCents > 0) {
                    $promotionAllocations = $this->allocateDiscount($lines, $promotionDiscountCents, $promotionEligibleIds, $lineDiscounts);
                    foreach ($promotionAllocations as $productId => $amount) {
                        $lineDiscounts[$productId] = ($lineDiscounts[$productId] ?? 0) + $amount;
                    }
                }
                $membershipDiscountCents = array_sum($this->allocateDiscount($lines, $membershipDiscountCents, $allProductIds));
                $promotionDiscountCents = array_sum($promotionAllocations ?? []);
                $discountCents = array_sum($lineDiscounts);
                // Tax remains zero until a server-managed tax setting is configured.
                $taxCents = 0;
                $grandTotalCents = max(0, $subtotalCents - $discountCents + $taxCents);
                $paidCents = 0;
                $cashPaidCents = 0;
                $nonCashPaidCents = 0;
                foreach ($data['payments'] as $payment) {
                    $amountCents = $this->toCents((float) $payment['amount']);
                    $paidCents += $amountCents;
                    if ($payment['method'] === 'cash') {
                        $cashPaidCents += $amountCents;
                    } else {
                        $nonCashPaidCents += $amountCents;
                    }
                }
                if ($nonCashPaidCents > $grandTotalCents) {
                    throw ValidationException::withMessages(['payments' => 'Pembayaran non-tunai tidak boleh melebihi total transaksi.']);
                }
                if ($paidCents < $grandTotalCents) {
                    throw ValidationException::withMessages(['payments' => 'Jumlah pembayaran masih kurang.']);
                }
                $changeCents = max(0, $paidCents - $grandTotalCents);
                if ($changeCents > $cashPaidCents) {
                    throw ValidationException::withMessages(['payments' => 'Kembalian hanya dapat diberikan dari pembayaran tunai.']);
                }

                // Lock every balance in stable product order before deducting any stock.
                foreach ($productIds as $productId) {
                    DB::table('stock_balances')->insertOrIgnore([
                        'product_id' => $productId, 'location_id' => $location->id,
                        'quantity' => 0, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $balances = DB::table('stock_balances')->where('location_id', $location->id)->whereIn('product_id', $productIds)
                    ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
                foreach ($lines as $line) {
                    $balance = $balances->get($line['product']->id);
                    if ($offlineContext) {
                        $deviceQuota = (int) DB::table('offline_stock_allocations')
                            ->where('pos_device_id', $offlineContext['device_id'])
                            ->where('location_id', $location->id)
                            ->where('product_id', $line['product']->id)
                            ->where('status', 'active')
                            ->selectRaw('COALESCE(SUM(allocated_quantity - consumed_quantity), 0) as remaining')
                            ->value('remaining');
                        $physicalAvailable = $balance
                            ? (int) $balance->quantity - (int) $balance->reserved_quantity
                            : 0;
                        if (! $balance || $deviceQuota < $line['quantity'] || $physicalAvailable < $line['quantity']) {
                            throw ValidationException::withMessages(['items' => 'Kuota offline perangkat atau stok fisik '.$line['product']->name.' tidak mencukupi.']);
                        }
                    } else {
                        $offlineAllocated = (int) DB::table('offline_stock_allocations')
                            ->where('location_id', $location->id)
                            ->where('product_id', $line['product']->id)
                            ->where('status', 'active')
                            ->selectRaw('COALESCE(SUM(allocated_quantity - consumed_quantity), 0) as remaining')
                            ->value('remaining');
                        $onlineAvailable = $balance
                            ? (int) $balance->quantity - (int) $balance->reserved_quantity - $offlineAllocated
                            : 0;
                        if (! $balance || $onlineAvailable < $line['quantity']) {
                            throw ValidationException::withMessages(['items' => 'Stok '.$line['product']->name.' tidak mencukupi untuk penjualan online setelah kuota offline perangkat diperhitungkan.']);
                        }
                    }
                }

                $sale = Sale::query()->create([
                    'sale_number' => 'POS-'.now()->format('Ymd').'-'.Str::upper(Str::random(7)),
                    'idempotency_key' => $data['idempotency_key'], 'request_fingerprint' => $fingerprint,
                    'source' => $offlineContext ? 'offline' : 'online',
                    'pos_device_id' => $offlineContext['device_id'] ?? null,
                    'local_transaction_id' => $offlineContext['local_transaction_id'] ?? null,
                    'location_id' => $location->id, 'event_id' => $event?->id, 'customer_id' => $customer?->id,
                    'membership_tier_id' => $tier?->id, 'cashier_id' => $cashier->id, 'sales_person_id' => $salesPersonId,
                    'channel' => $channel, 'status' => 'completed',
                    'subtotal' => $this->fromCents($subtotalCents), 'discount_amount' => $this->fromCents($discountCents),
                    'membership_discount_amount' => $this->fromCents($membershipDiscountCents),
                    'promotion_discount_amount' => $this->fromCents($promotionDiscountCents),
                    'tax_amount' => $this->fromCents($taxCents), 'grand_total' => $this->fromCents($grandTotalCents),
                    'paid_amount' => $this->fromCents($paidCents), 'change_amount' => $this->fromCents($changeCents),
                    'promotion_code' => $promotion?->code, 'voucher_code' => $voucher?->code,
                    'customer_name_snapshot' => $customer?->name, 'member_number_snapshot' => $customer?->member_number,
                    'notes' => $data['notes'] ?? null, 'completed_at' => now(),
                ]);

                foreach ($lines as $line) {
                    $lineDiscount = min($line['line_subtotal_cents'], $lineDiscounts[$line['product']->id] ?? 0);
                    $sale->items()->create([
                        'product_id' => $line['product']->id, 'product_name_snapshot' => $line['product']->name,
                        'sku_snapshot' => $line['product']->sku, 'quantity' => $line['quantity'],
                        'unit_price' => $this->fromCents($line['unit_price_cents']),
                        'unit_cost_snapshot' => $this->fromCents($line['unit_cost_cents']),
                        'discount_amount' => $this->fromCents($lineDiscount),
                        'line_total' => $this->fromCents($line['line_subtotal_cents'] - $lineDiscount),
                    ]);
                    $balance = $balances->get($line['product']->id);
                    DB::table('stock_balances')->where('id', $balance->id)->decrement('quantity', $line['quantity']);
                    if ($offlineContext) {
                        $remainingToConsume = $line['quantity'];
                        $allocations = DB::table('offline_stock_allocations')
                            ->where('pos_device_id', $offlineContext['device_id'])
                            ->where('location_id', $location->id)
                            ->where('product_id', $line['product']->id)
                            ->where('status', 'active')
                            ->orderBy('id')->lockForUpdate()->get();
                        foreach ($allocations as $allocation) {
                            if ($remainingToConsume < 1) break;
                            $availableQuota = (int) $allocation->allocated_quantity - (int) $allocation->consumed_quantity;
                            $take = min($availableQuota, $remainingToConsume);
                            if ($take > 0) {
                                DB::table('offline_stock_allocations')->where('id', $allocation->id)->increment('consumed_quantity', $take);
                                $remainingToConsume -= $take;
                            }
                        }
                        if ($remainingToConsume > 0) {
                            throw ValidationException::withMessages(['items' => 'Kuota offline berubah saat sinkronisasi. Transaksi perlu ditinjau.']);
                        }
                    }
                    DB::table('stock_movements')->insert([
                        'product_id' => $line['product']->id, 'location_id' => $location->id, 'movement_type' => 'sale',
                        'quantity' => -$line['quantity'], 'reference_type' => 'sale', 'reference_number' => $sale->sale_number,
                        'created_by' => $cashier->id, 'created_at' => now(),
                    ]);
                }
                foreach ($data['payments'] as $payment) {
                    $sale->payments()->create([
                        'method' => $payment['method'], 'amount' => $payment['amount'],
                        'reference_number' => $payment['reference_number'] ?? null, 'paid_at' => now(),
                    ]);
                }
                if ($promotion) $promotion->increment('usage_count');
                if ($voucher) $voucher->increment('usage_count');

                $pointsEarned = 0;
                if ($customer?->is_member && $tier?->can_earn_points) {
                    // One point is earned for every Rp10,000 net spend.
                    $pointsEarned = (int) floor($grandTotalCents / 1_000_000);
                    if ($pointsEarned > 0) {
                        $customer->points_balance += $pointsEarned;
                        $newTier = MembershipTier::query()->where('is_active', true)
                            ->where('minimum_points', '<=', $customer->points_balance)->orderByDesc('minimum_points')->first();
                        if ($newTier) $customer->membership_tier_id = $newTier->id;
                        $customer->save();
                        DB::table('customer_points_ledger')->insert([
                            'customer_id' => $customer->id, 'points_change' => $pointsEarned,
                            'balance_after' => $customer->points_balance, 'reason' => 'Poin transaksi '.$sale->sale_number,
                            'reference_number' => $sale->sale_number, 'created_by' => $cashier->id, 'created_at' => now(),
                        ]);
                    }
                }
                $sale->update(['points_earned' => $pointsEarned]);
                DB::table('audit_logs')->insert([
                    'user_id' => $cashier->id, 'action' => 'sale.completed', 'subject_type' => Sale::class, 'subject_id' => $sale->id,
                    'after_data' => json_encode(['sale_number' => $sale->sale_number, 'grand_total' => $sale->grand_total, 'channel' => $channel]),
                    'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
                ]);
                return $sale->load(['items', 'payments', 'customer.membershipTier', 'event', 'location', 'cashier', 'salesPerson']);
            }, 3);
        } catch (QueryException $exception) {
            $existing = Sale::query()->where('idempotency_key', $data['idempotency_key'])
                ->with(['items', 'payments', 'customer.membershipTier', 'event', 'location', 'cashier', 'salesPerson'])->first();
            if (! $existing) throw $exception;
            if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                throw ValidationException::withMessages(['idempotency_key' => 'Kunci transaksi ini sudah dipakai untuk isi transaksi yang berbeda.']);
            }
            return $existing;
        }
    }

    private function requestFingerprint(array $data, ?array $offlineContext = null): string
    {
        $items = collect($data['items'])->map(fn ($item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
            'unit_price' => isset($item['unit_price']) ? number_format((float) $item['unit_price'], 2, '.', '') : null,
        ])->sortBy('product_id')->values()->all();
        $payments = collect($data['payments'])->map(fn ($payment) => [
            'method' => (string) $payment['method'],
            'amount' => number_format((float) $payment['amount'], 2, '.', ''),
            'reference_number' => (string) ($payment['reference_number'] ?? ''),
        ])->values()->all();
        $payload = [
            'channel' => (string) $data['channel'],
            'event_id' => isset($data['event_id']) ? (int) $data['event_id'] : null,
            'sales_person_id' => isset($data['sales_person_id']) ? (int) $data['sales_person_id'] : null,
            'customer_id' => isset($data['customer_id']) ? (int) $data['customer_id'] : null,
            'promotion_code' => Str::upper(trim((string) ($data['promotion_code'] ?? ''))),
            'voucher_code' => Str::upper(trim((string) ($data['voucher_code'] ?? ''))),
            'notes' => (string) ($data['notes'] ?? ''), 'items' => $items, 'payments' => $payments,
            'offline_device_id' => $offlineContext['device_id'] ?? null,
            'local_transaction_id' => $offlineContext['local_transaction_id'] ?? null,
        ];
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function promotionIsValid(Promotion $promotion, int $subtotalCents, ?int $tierId): bool
    {
        $now = now();
        return $promotion->is_active
            && (! $promotion->starts_at || $promotion->starts_at->lte($now))
            && (! $promotion->ends_at || $promotion->ends_at->gte($now))
            && ($promotion->usage_limit === null || $promotion->usage_count < $promotion->usage_limit)
            && $subtotalCents >= $this->toCents((float) $promotion->minimum_purchase)
            && (! $promotion->membership_tier_id || $promotion->membership_tier_id === $tierId);
    }

    private function calculatePromotionDiscount(Promotion $promotion, array $lines, int $subtotalCents): int
    {
        $eligibleCents = $subtotalCents;
        if ($promotion->applies_to !== 'order') {
            $targets = DB::table('promotion_products')->where('promotion_id', $promotion->id)->get();
            $eligibleProductIds = $targets->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();
            $eligibleCategoryIds = $targets->pluck('category_id')->filter()->map(fn ($id) => (int) $id)->all();
            $eligibleCents = 0;
            foreach ($lines as $line) {
                $product = $line['product'];
                $matches = in_array($product->id, $eligibleProductIds, true)
                    || ($product->category_id && in_array((int) $product->category_id, $eligibleCategoryIds, true));
                if ($matches) $eligibleCents += $line['line_subtotal_cents'];
            }
        }
        if ($eligibleCents < 1) return 0;
        $value = (float) $promotion->discount_value;
        $discount = $promotion->discount_type === 'percent'
            ? (int) round($eligibleCents * ($value / 100)) : $this->toCents($value);
        if ($promotion->maximum_discount !== null) $discount = min($discount, $this->toCents((float) $promotion->maximum_discount));
        return min($eligibleCents, max(0, $discount));
    }

    /** @return array<int> */
    private function promotionEligibleProductIds(Promotion $promotion, array $lines): array
    {
        if ($promotion->applies_to === 'order') return array_map(fn ($line) => $line['product']->id, $lines);
        $targets = DB::table('promotion_products')->where('promotion_id', $promotion->id)->get();
        $productIds = $targets->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();
        $categoryIds = $targets->pluck('category_id')->filter()->map(fn ($id) => (int) $id)->all();
        return array_values(array_map(
            fn ($line) => $line['product']->id,
            array_filter($lines, fn ($line) => in_array($line['product']->id, $productIds, true)
                || ($line['product']->category_id && in_array((int) $line['product']->category_id, $categoryIds, true))),
        ));
    }

    /** @return array<int, int> product ID => allocated discount in cents */
    private function allocateDiscount(array $lines, int $amountCents, array $eligibleProducts, array $alreadyAllocated = []): array
    {
        $eligibleIds = array_map(fn ($product) => is_object($product) ? (int) $product->id : (int) $product, $eligibleProducts);
        $eligibleLines = array_values(array_filter($lines, fn ($line) => in_array((int) $line['product']->id, $eligibleIds, true)));
        $eligibleSubtotal = array_sum(array_map(
            fn ($line) => max(0, (int) $line['line_subtotal_cents'] - (int) ($alreadyAllocated[$line['product']->id] ?? 0)),
            $eligibleLines,
        ));
        $allocations = [];
        if ($amountCents < 1 || $eligibleSubtotal < 1) return $allocations;
        $amountCents = min($amountCents, $eligibleSubtotal);
        $remaining = $amountCents;
        foreach ($eligibleLines as $line) {
            $productId = (int) $line['product']->id;
            $availableForLine = max(0, (int) $line['line_subtotal_cents'] - (int) ($alreadyAllocated[$productId] ?? 0));
            $share = (int) floor($amountCents * ($availableForLine / $eligibleSubtotal));
            $share = min($availableForLine, max(0, $share));
            $allocations[$productId] = $share;
            $remaining -= $share;
        }
        foreach ($eligibleLines as $line) {
            if ($remaining < 1) break;
            $productId = (int) $line['product']->id;
            $availableForLine = max(0, (int) $line['line_subtotal_cents']
                - (int) ($alreadyAllocated[$productId] ?? 0)
                - (int) ($allocations[$productId] ?? 0));
            $extra = min($availableForLine, $remaining);
            $allocations[$productId] = (int) ($allocations[$productId] ?? 0) + $extra;
            $remaining -= $extra;
        }
        return $allocations;
    }

    private function toCents(float $amount): int { return (int) round($amount * 100); }
    private function fromCents(int $amount): float { return round($amount / 100, 2); }
}
