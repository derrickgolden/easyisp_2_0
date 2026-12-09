<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SmartOltWebhookEvent;
use Illuminate\Http\Request;

class SmartOltWebhookEventController extends Controller
{
    public function index(Request $request)
    {
        $events = SmartOltWebhookEvent::query()
            ->where('organization_id', $request->user()->organization_id)
            ->orderByDesc('received_at')
            ->get([
                'id',
                'event_id',
                'event_type',
                'payload',
                'processing_status',
                'error_message',
                'received_at',
                'processed_at',
            ]);

        return response()->json(['events' => $events]);
    }
}
