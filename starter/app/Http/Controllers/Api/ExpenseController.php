<?php

namespace App\Http\Controllers\Api;

use App\Models\Expense;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExpenseController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('expenses.manage'), 403);
        return response()->json(Expense::query()->with(['event:id,name,event_code', 'creator:id,name'])
            ->when($request->filled('event_id'), fn ($q) => $q->where('event_id', $request->integer('event_id')))
            ->when($request->boolean('store_only'), fn ($q) => $q->whereNull('event_id'))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')->toString()))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('expense_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('expense_date', '<=', $request->date('to')))
            ->latest('expense_date')->latest('id')->paginate(min(max($request->integer('per_page', 30), 1), 100)));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('expenses.manage'), 403);
        $data = $request->validate([
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'category' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:180'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $expense = DB::transaction(function () use ($data, $request): Expense {
            $expense = Expense::query()->create([
                ...$data, 'expense_number' => 'EXP-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                'created_by' => $request->user()->id,
            ]);
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id, 'action' => 'expense.created', 'subject_type' => Expense::class, 'subject_id' => $expense->id,
                'after_data' => json_encode(['expense_number' => $expense->expense_number, 'amount' => $data['amount'], 'category' => $data['category']]),
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
            ]);
            return $expense;
        });
        return response()->json($expense->load(['event:id,name,event_code', 'creator:id,name']), 201);
    }

    public function destroy(Request $request, Expense $expense): JsonResponse
    {
        abort_unless($request->user()->can('expenses.manage'), 403);
        DB::transaction(function () use ($expense, $request): void {
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id, 'action' => 'expense.deleted', 'subject_type' => Expense::class, 'subject_id' => $expense->id,
                'before_data' => json_encode(['expense_number' => $expense->expense_number, 'amount' => $expense->amount]),
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
            ]);
            $expense->delete();
        });
        return response()->json(['message' => 'Biaya dihapus.']);
    }
}
