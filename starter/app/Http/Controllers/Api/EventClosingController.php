<?php

namespace App\Http\Controllers\Api;

use App\Models\Event;
use App\Models\EventClosing;
use App\Services\EventClosingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EventClosingController
{
    public function store(Request $request, Event $event, EventClosingService $service): JsonResponse
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $data = $request->validate([
            'notes' => ['nullable', 'string'], 'items' => ['required', 'array'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.counted_quantity' => ['required', 'integer', 'min:0'],
            'items.*.return_quantity' => ['required', 'integer', 'min:0'],
            'items.*.damaged_quantity' => ['required', 'integer', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);
        return response()->json($service->submit($event, $data, $request->user()->id), 201);
    }

    public function approve(Request $request, EventClosing $closing, EventClosingService $service): JsonResponse
    {
        abort_unless($request->user()->can('events.close'), 403);
        return response()->json($service->approve($closing, $request->user()->id));
    }
}
