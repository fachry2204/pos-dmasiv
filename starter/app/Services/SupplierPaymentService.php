<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\PurchasePayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payments to suppliers against received invoices. The paid amount is kept on
 * the purchase row and updated under a row lock, so two payments can never
 * push an invoice above its total.
 */
final class SupplierPaymentService
{
    public function pay(Purchase $purchase, array $data, int $actorId): PurchasePayment
    {
        return DB::transaction(function () use ($purchase, $data, $actorId): PurchasePayment {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'received') {
                throw ValidationException::withMessages(['status' => 'Pembayaran hanya dapat dicatat untuk barang masuk yang sudah diterima.']);
            }
            $amountCents = (int) round((float) $data['amount'] * 100);
            $outstandingCents = (int) round((float) $locked->grand_total * 100) - (int) round((float) $locked->paid_amount * 100) - (int) round((float) $locked->returned_amount * 100);
            if ($amountCents < 1) {
                throw ValidationException::withMessages(['amount' => 'Jumlah pembayaran harus lebih dari nol.']);
            }
            if ($amountCents > $outstandingCents) {
                throw ValidationException::withMessages(['amount' => 'Jumlah melebihi sisa hutang faktur ini (Rp '.number_format($outstandingCents / 100, 0, ',', '.').').']);
            }

            $payment = PurchasePayment::query()->create([
                'purchase_id' => $locked->id, 'amount' => $amountCents / 100, 'method' => $data['method'],
                'reference_number' => $data['reference_number'] ?? null, 'paid_at' => $data['paid_at'] ?? now(),
                'notes' => $data['notes'] ?? null, 'created_by' => $actorId,
            ]);
            $newPaidCents = (int) round((float) $locked->paid_amount * 100) + $amountCents;
            $locked->update(['paid_amount' => $newPaidCents / 100]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId, 'action' => 'purchase.paid', 'subject_type' => Purchase::class, 'subject_id' => $locked->id,
                'after_data' => json_encode(['purchase_number' => $locked->purchase_number, 'amount' => $amountCents / 100, 'method' => $data['method'], 'remaining' => ($outstandingCents - $amountCents) / 100]),
                'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now(),
            ]);
            return $payment;
        }, 3);
    }
}
