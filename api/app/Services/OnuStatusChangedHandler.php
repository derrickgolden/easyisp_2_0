<?php

namespace App\Services;

use App\Models\SmartOltWebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OnuStatusChangedHandler
{
    public function __construct(private MissingOnuDetailsHandler $missingOnuDetailsHandler) {}

    public function handle(SmartOltWebhookEvent $event): void
    {
        $payload = $event->payload ?? [];
        $validator = Validator::make($payload, [
            'timestamp' => ['nullable', 'date'],
            'data' => ['required', 'array'],
            'data.onus' => ['required', 'array', 'min:1'],
            'data.onus.*' => ['required', 'array'],
            'data.onus.*.unique_external_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.sn' => ['nullable', 'string', 'max:100'],
            'data.onus.*.status' => ['required', 'string', 'max:32'],
            'data.onus.*.last_status_change' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        foreach ($payload['data']['onus'] as $onu) {
            $externalId = $this->identifier($onu['unique_external_id'] ?? null);
            $serialNumber = $this->identifier($onu['sn'] ?? null);

            if ($externalId === null && $serialNumber === null) {
                throw ValidationException::withMessages([
                    'data.onus' => 'Each status change must identify an ONU.',
                ]);
            }

            $changedAt = Carbon::parse(
                $onu['last_status_change']
                    ?? $payload['timestamp']
                    ?? $event->received_at,
                config('app.timezone'),
            )->setMicrosecond(0);

            $query = DB::table('smartolt_onus')
                ->where('organization_id', $event->organization_id);

            if ($externalId !== null) {
                $query->where('unique_external_id', $externalId);
            } elseif ($serialNumber !== null) {
                $query->where('sn', $serialNumber);
            }

            $storedOnu = $query->lockForUpdate()->first(['id', 'status_changed_at']);

            if ($storedOnu === null && $externalId !== null && $serialNumber !== null) {
                $storedOnu = DB::table('smartolt_onus')
                    ->where('organization_id', $event->organization_id)
                    ->where('sn', $serialNumber)
                    ->lockForUpdate()
                    ->first(['id', 'status_changed_at']);
            }

            if ($storedOnu === null && $externalId !== null) {
                $this->missingOnuDetailsHandler->ensureForOnu($event, $onu);
                $storedOnu = DB::table('smartolt_onus')
                    ->where('organization_id', $event->organization_id)
                    ->where('unique_external_id', $externalId)
                    ->lockForUpdate()
                    ->first(['id', 'status_changed_at']);
            }

            if ($storedOnu === null) {
                Log::warning('SmartOLT status change did not match a stored ONU.', [
                    'organization_id' => $event->organization_id,
                    'event_id' => $event->event_id,
                ]);

                continue;
            }

            $storedChangedAt = $storedOnu->status_changed_at !== null
                ? Carbon::parse($storedOnu->status_changed_at, config('app.timezone'))
                : null;

            if ($storedChangedAt !== null && $changedAt->lessThanOrEqualTo($storedChangedAt)) {
                continue;
            }

            DB::table('smartolt_onus')
                ->where('id', $storedOnu->id)
                ->update([
                    'status' => $onu['status'],
                    'status_changed_at' => $changedAt->toDateTimeString(),
                    'updated_at' => now(),
                ]);
        }
    }

    private function identifier(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
