<?php

namespace App\Services;

use App\Models\SmartOltWebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OnuSignalReadingHandler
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
            'data.onus.*.name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.onu' => ['nullable', 'string', 'max:32'],
            'data.onus.*.port' => ['nullable', 'string', 'max:32'],
            'data.onus.*.board' => ['nullable', 'string', 'max:32'],
            'data.onus.*.olt_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.rx1310' => ['nullable', 'numeric'],
            'data.onus.*.rx1490' => ['nullable', 'numeric'],
            'data.onus.*.band' => ['nullable', 'string', 'max:32'],
            'data.onus.*.reading_at' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        foreach ($payload['data']['onus'] as $onu) {
            $externalId = $this->identifier($onu['unique_external_id'] ?? null);
            $serialNumber = $this->identifier($onu['sn'] ?? null);

            if ($externalId === null && $serialNumber === null) {
                throw ValidationException::withMessages([
                    'data.onus' => 'Each signal reading must identify an ONU.',
                ]);
            }

            $readingAt = Carbon::parse(
                $onu['reading_at'] ?? $payload['timestamp'] ?? $event->received_at,
                config('app.timezone'),
            )->setTimezone(config('app.timezone'))->setMicrosecond(0);

            $query = DB::table('smartolt_onus')
                ->where('organization_id', $event->organization_id);

            if ($externalId !== null) {
                $query->where('unique_external_id', $externalId);
            } elseif ($serialNumber !== null) {
                $query->where('sn', $serialNumber);
            }

            $storedOnu = $query->lockForUpdate()->first(['id', 'signal_updated_at']);

            if ($storedOnu === null && $externalId !== null && $serialNumber !== null) {
                $storedOnu = DB::table('smartolt_onus')
                    ->where('organization_id', $event->organization_id)
                    ->where('sn', $serialNumber)
                    ->lockForUpdate()
                    ->first(['id', 'signal_updated_at']);
            }

            if ($storedOnu === null && $externalId !== null) {
                $this->missingOnuDetailsHandler->ensureForOnu($event, $onu);
                $storedOnu = DB::table('smartolt_onus')
                    ->where('organization_id', $event->organization_id)
                    ->where('unique_external_id', $externalId)
                    ->lockForUpdate()
                    ->first(['id', 'signal_updated_at']);
            }

            if ($storedOnu === null) {
                Log::warning('SmartOLT signal reading did not match a stored ONU.', [
                    'organization_id' => $event->organization_id,
                    'event_id' => $event->event_id,
                ]);

                continue;
            }

            $storedReadingAt = $storedOnu->signal_updated_at !== null
                ? Carbon::parse($storedOnu->signal_updated_at, config('app.timezone'))
                : null;

            if ($storedReadingAt !== null && $readingAt->lessThanOrEqualTo($storedReadingAt)) {
                continue;
            }

            $updates = [
                'signal_updated_at' => $readingAt->toDateTimeString(),
                'updated_at' => now(),
            ];

            foreach ([
                'olt_id' => 'olt_id',
                'name' => 'name',
                'board' => 'board',
                'port' => 'port',
                'onu' => 'onu_number',
                'rx1310' => 'rx_1310',
                'rx1490' => 'rx_1490',
                'band' => 'signal_quality',
            ] as $source => $column) {
                if (array_key_exists($source, $onu)) {
                    $updates[$column] = $onu[$source] === null ? null : (string) $onu[$source];
                }
            }

            DB::table('smartolt_onus')
                ->where('id', $storedOnu->id)
                ->update($updates);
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
