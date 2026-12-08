<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\SmartOltWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;

class SmartOltWebhookController extends Controller
{
    public function store(Request $request, string $token): JsonResponse
    {
        Log::info('Received SmartOLT webhook', [
            'token' => $token,
            'payload' => $request->json()->all(),
        ]);
        $organization = Organization::where('callback_token', $token)->first();

        if (! $organization) {
            Log::warning('Invalid SmartOLT webhook token', [
                'token' => $token,
            ]);
            return response()->json(['message' => 'Invalid webhook token.'], 404);
        }

        $payload = $request->json()->all();
        $validated = Validator::make($payload, [
            'event_id' => ['required', 'string', 'max:100'],
            'event_type' => ['required', 'string', 'max:64'],
        ])->validate();

        $event = SmartOltWebhookEvent::firstOrCreate(
            [
                'organization_id' => $organization->id,
                'event_id' => $validated['event_id'],
            ],
            [
                'event_type' => $validated['event_type'],
                'payload' => $payload,
            ],
        );

        return response()->json([
            'status' => 'received',
            'duplicate' => ! $event->wasRecentlyCreated,
        ]);
    }
}
