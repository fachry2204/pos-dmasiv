<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuditLogController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $rows = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
            ->when($request->filled('action'), fn ($q) => $q->where('audit_logs.action', 'like', $request->string('action')->toString().'%'))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('audit_logs.created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('audit_logs.created_at', '<=', $request->date('to')))
            ->orderByDesc('audit_logs.id')
            ->select(['audit_logs.id', 'audit_logs.action', 'audit_logs.subject_type', 'audit_logs.subject_id', 'audit_logs.before_data', 'audit_logs.after_data', 'audit_logs.ip_address', 'audit_logs.created_at', 'users.name as user_name'])
            ->paginate(min(max($request->integer('per_page', 50), 1), 200));
        return response()->json($rows);
    }
}
