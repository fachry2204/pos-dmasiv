<?php

namespace App\Http\Controllers\Api;

use App\Models\Sale;
use App\Models\User;
use App\Services\SaleCheckoutService;
use App\Services\SaleVoidService;
use App\Services\SaleRefundService;
use App\Services\SupervisorApproval;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SaleController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('sales.view') || $request->user()->can('reports.view'), 403);
        $sales = Sale::query()->with(['customer:id,name,phone', 'event:id,name,event_code', 'cashier:id,name', 'salesPerson:id,name', 'location:id,name,type'])->withCount('items')
            ->when(! $request->user()->can('reports.view') && ! $request->user()->can('events.manage'), function ($query) use ($request): void {
                $query->where(fn ($sub) => $sub->where('cashier_id', $request->user()->id)->orWhere('sales_person_id', $request->user()->id));
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('channel'), fn ($query) => $query->where('channel', $request->string('channel')->toString()))
            ->when($request->filled('event_id'), fn ($query) => $query->where('event_id', $request->integer('event_id')))
            ->when($request->filled('from'), fn ($query) => $query->whereDate('completed_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('completed_at', '<=', $request->date('to')))
            ->latest('completed_at')->paginate(min(max($request->integer('per_page', 20), 1), 100));
        return response()->json($sales);
    }

    public function store(Request $request, SaleCheckoutService $service): JsonResponse
    {
        $data = $this->validatedCart($request, true);
        $sale = $service->checkout($request->user(), $data);
        return response()->json($sale, $sale->wasRecentlyCreated ? 201 : 200);
    }

    public function quote(Request $request, SaleCheckoutService $service): JsonResponse
    {
        $data = $this->validatedCart($request, false);
        return response()->json($service->quote($request->user(), $data));
    }

    private function validatedCart(Request $request, bool $withPayments): array
    {
        $channel = $request->input('channel', 'store');
        abort_unless($channel === 'event' ? $request->user()->can('pos.event') : $request->user()->can('pos.store'), 403);
        $rules = [
            'channel' => ['required', 'in:store,event'],
            'event_id' => ['required_if:channel,event', 'nullable', 'integer', 'exists:events,id'],
            'sales_person_id' => ['nullable', 'integer', 'exists:users,id'], 'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'promotion_code' => ['nullable', 'string', 'max:50'], 'voucher_code' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'], 'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ];
        if ($withPayments) {
            $rules += [
                'idempotency_key' => ['required', 'string', 'max:100'],
                'payments' => ['required', 'array', 'min:1'],
                'payments.*.method' => ['required', 'in:cash,transfer,debit,credit,qris,other'],
                'payments.*.amount' => ['required', 'numeric', 'min:0'], 'payments.*.reference_number' => ['nullable', 'string', 'max:100'],
            ];
        }
        return $request->validate($rules);
    }

    public function void(Request $request, Sale $sale, SaleVoidService $service): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->can('sales.void') || $sale->cashier_id === $actor->id || $sale->sales_person_id === $actor->id, 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'approver_email' => [$actor->can('sales.void') ? 'nullable' : 'required', 'email'],
            'approver_password' => ['required_with:approver_email', 'nullable', 'string'],
        ]);
        $approver = $actor;
        if (! $actor->can('sales.void')) {
            $approver = User::query()->where('email', $data['approver_email'])->first();
            if (! $approver || ! Hash::check((string) $data['approver_password'], $approver->password)) {
                throw ValidationException::withMessages(['approver_email' => 'Email atau password supervisor tidak sesuai.']);
            }
            if ($approver->id === $actor->id || ! $approver->can('sales.void')) {
                throw ValidationException::withMessages(['approver_email' => 'Akun ini tidak berwenang menyetujui pembatalan transaksi.']);
            }
        }
        return response()->json($service->void($sale, $actor, $approver, trim($data['reason'])));
    }

    public function refund(Request $request, Sale $sale, SaleRefundService $service): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->can('sales.void') || $sale->cashier_id === $actor->id || $sale->sales_person_id === $actor->id, 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'method' => ['required', 'in:cash,transfer,debit,credit,qris,other'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct', 'exists:sale_items,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'approver_email' => [$actor->can('sales.void') ? 'nullable' : 'required', 'email'],
            'approver_password' => ['nullable', 'required_with:approver_email', 'string'],
        ]);
        $approver = SupervisorApproval::resolve($actor, $data, 'sales.void');
        return response()->json($service->refund($sale, $data['items'], $data['method'], trim($data['reason']), $actor, $approver), 201);
    }

    public function show(Request $request, Sale $sale): JsonResponse
    {
        abort_unless($request->user()->can('reports.view') || $request->user()->can('events.manage') ||
            $sale->cashier_id === $request->user()->id || $sale->sales_person_id === $request->user()->id, 403);
        return response()->json($sale->load(['items.product', 'payments', 'customer.membershipTier', 'event', 'cashier', 'salesPerson', 'location', 'voidedBy:id,name', 'voidApprover:id,name']));
    }
}
