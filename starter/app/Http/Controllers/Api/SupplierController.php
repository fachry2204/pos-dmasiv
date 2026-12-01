<?php

namespace App\Http\Controllers\Api;

use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use App\Support\SafeDelete;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SupplierController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage') || $request->user()->can('inventory.manage'), 403);
        return response()->json(Supplier::query()->withCount(['purchases' => fn ($q) => $q->where('status', 'received')])
            ->when($request->filled('search'), fn ($query) => \App\Support\WordSearch::apply($query, $request->string('search')->toString(), fn ($q, $like) => $q
                ->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('contact_person', 'like', $like)))
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')->paginate(min(max($request->integer('per_page', 50), 1), 200)));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        if ($request->filled('code')) $request->merge(['code' => Str::upper(trim((string) $request->input('code')))]);
        $data = $request->validate($this->rules());
        $supplier = Supplier::query()->create([...$data, 'code' => $data['code'] ?? 'SUP-'.Str::upper(Str::random(6)), 'is_active' => $data['is_active'] ?? true]);
        return response()->json($supplier, 201);
    }

    public function update(Request $request, Supplier $supplier): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        if ($request->filled('code')) $request->merge(['code' => Str::upper(trim((string) $request->input('code')))]);
        $supplier->update($request->validate($this->rules($supplier)));
        return response()->json($supplier->refresh());
    }

    private function rules(?Supplier $supplier = null): array
    {
        $required = $supplier ? 'sometimes' : 'required';
        return [
            'code' => ['sometimes', 'nullable', 'string', 'max:40', 'alpha_dash', Rule::unique('suppliers', 'code')->ignore($supplier?->id)],
            'name' => [$required, 'string', 'max:180'], 'contact_person' => ['sometimes', 'nullable', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'], 'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string'], 'notes' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function destroy(Request $request, Supplier $supplier): JsonResponse
    {
        abort_unless($request->user()->can('purchases.manage'), 403);
        SafeDelete::guard('Supplier', ['pembelian' => SafeDelete::count('purchases', 'supplier_id', $supplier->id)]);
        SafeDelete::audit($request, 'supplier.deleted', Supplier::class, $supplier->id, ['code' => $supplier->code, 'name' => $supplier->name]);
        $supplier->delete();
        return response()->json(['message' => 'Supplier dihapus.']);
    }
}
