<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessSmartOltWebhookEvent;
use App\Models\Organization;
use App\Models\SmartOltWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use JsonException;
use Throwable;

class SmartOltWebhookController extends Controller
{
    public function store(Request $request, string $token): JsonResponse
    {
        $organization = Organization::where('callback_token', $token)->first();

        if (! $organization) {
            return response()->json(['message' => 'Invalid webhook token.'], 404);
        }

        $secret = trim((string) data_get($organization->settings ?? [], 'olt-gateway.smartolt_webhook_secret', ''));

        if ($secret === '') {
            return response()->json(['message' => 'SmartOLT webhook signing secret is not configured.'], 503);
        }

        $rawPayload = $request->getContent();
        $webhookId = $request->header('webhook-id');

        if (! $this->hasValidSignature($request, $secret, $rawPayload)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        try {
            $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Webhook payload must be valid JSON.'], 400);
        }

        if (! is_array($payload) || array_is_list($payload)) {
            return response()->json(['message' => 'Webhook payload must be a JSON object.'], 422);
        }

        $validator = Validator::make([
            'event_id' => $webhookId,
            'event_type' => $payload['event_type'] ?? $payload['type'] ?? null,
        ], [
            'event_id' => ['required', 'string', 'max:100'],
            'event_type' => ['required', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Invalid webhook metadata.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        if ($validated['event_type'] === 'webhook.test') {
            return response()->json([
                'status' => 'ok',
                'message' => 'SmartOLT webhook test verified.',
            ]);
        }

        $event = DB::transaction(function () use ($organization, $validated, $payload): SmartOltWebhookEvent {
            $event = SmartOltWebhookEvent::firstOrCreate(
                [
                    'organization_id' => $organization->id,
                    'event_id' => $validated['event_id'],
                ],
                [
                    'event_type' => $validated['event_type'],
                    'payload' => $payload,
                    'received_at' => now(),
                ],
            );

            return $event;
        });

        if ($event->processing_status !== 'processed') {
            try {
                ProcessSmartOltWebhookEvent::dispatch($event->id)
                    ->onConnection('database');
            } catch (Throwable $exception) {
                Log::error('Could not queue SmartOLT webhook event processing.', [
                    'event_id' => $event->event_id,
                    'organization_id' => $event->organization_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json([
            'status' => 'received',
            'duplicate' => ! $event->wasRecentlyCreated,
        ]);
    }

    private function hasValidSignature(Request $request, string $secret, string $rawPayload): bool
    {
        $webhookId = $request->header('webhook-id');
        $timestamp = $request->header('webhook-timestamp');
        $signatureHeader = $request->header('webhook-signature');

        if (
            ! is_string($webhookId)
            || $webhookId === ''
            || ! is_string($timestamp)
            || ! ctype_digit($timestamp)
            || ! is_string($signatureHeader)
            || $signatureHeader === ''
        ) {
            return false;
        }

        if (abs(now()->timestamp - (int) $timestamp) > 300 || ! str_starts_with($secret, 'whsec_')) {
            return false;
        }

        $signingKey = base64_decode(substr($secret, 6), true);

        if ($signingKey === false || $signingKey === '') {
            return false;
        }

        $signedContent = $webhookId.'.'.$timestamp.'.'.$rawPayload;
        $expectedSignature = base64_encode(hash_hmac('sha256', $signedContent, $signingKey, true));

        foreach (preg_split('/\s+/', trim($signatureHeader)) ?: [] as $versionedSignature) {
            [$version, $signature] = array_pad(explode(',', $versionedSignature, 2), 2, null);

            if ($version === 'v1' && is_string($signature) && hash_equals($expectedSignature, $signature)) {
                return true;
            }
        }

        return false;
    }
}