<?php

namespace App\Services;

use App\Models\SmartOltWebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UnconfiguredOnuDetectedHandler
{
    public function handle(SmartOltWebhookEvent $event): void
    {
        $payload = $event->payload ?? [];
        $validator = Validator::make($payload, [
            'timestamp' => ['nullable', 'date'],
            'data' => ['required', 'array'],
            'data.onus' => ['required', 'array', 'min:1'],
            'data.onus.*' => ['required', 'array'],
            'data.onus.*.id' => ['nullable', 'integer', 'min:0'],
            'data.onus.*.sn' => ['required', 'string', 'max:100'],
            'data.onus.*.onu' => ['nullable', 'string', 'max:32'],
            'data.onus.*.port' => ['nullable', 'integer', 'min:0'],
            'data.onus.*.board' => ['nullable', 'integer', 'min:0'],
            'data.onus.*.olt_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.actions' => ['nullable', 'array'],
            'data.onus.*.pon_type' => ['nullable', 'string', 'max:32'],
            'data.onus.*.external_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.is_disabled' => ['nullable', 'boolean'],
            'data.onus.*.onu_type_id' => ['nullable', 'integer', 'min:0'],
            'data.onus.*.last_seen_at' => ['nullable', 'date'],
            'data.onus.*.first_seen_at' => ['nullable', 'date'],
            'data.onus.*.onu_type_name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.pon_description' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $now = now();
        $onuRows = array_map(
            fn (array $onu): array => [
                'organization_id' => $event->organization_id,
                'webhook_event_id' => $event->id,
                'smartolt_onu_id' => isset($onu['id']) ? (string) $onu['id'] : null,
                'serial_number' => (string) $onu['sn'],
                'onu_number' => isset($onu['onu']) ? (string) $onu['onu'] : null,
                'port' => $onu['port'] ?? null,
                'board' => $onu['board'] ?? null,
                'olt_id' => isset($onu['olt_id']) ? (string) $onu['olt_id'] : null,
                'actions' => isset($onu['actions']) ? json_encode($onu['actions'], JSON_THROW_ON_ERROR) : null,
                'pon_type' => $onu['pon_type'] ?? null,
                'external_id' => $onu['external_id'] ?? null,
                'is_disabled' => isset($onu['is_disabled']) ? (bool) $onu['is_disabled'] : null,
                'onu_type_id' => $onu['onu_type_id'] ?? null,
                'last_seen_at' => $this->nullableDateTime($onu['last_seen_at'] ?? null),
                'new_location' => $this->nullableJson($onu['new_location'] ?? null),
                'old_location' => $this->nullableJson($onu['old_location'] ?? null),
                'first_seen_at' => $this->nullableDateTime($onu['first_seen_at'] ?? null),
                'onu_type_name' => $onu['onu_type_name'] ?? null,
                'pon_description' => $onu['pon_description'] ?? null,
                'event_occurred_at' => $this->nullableDateTime($payload['timestamp'] ?? null),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $payload['data']['onus'],
        );

        DB::table('smartolt_unconfigured_onus')->upsert(
            $onuRows,
            ['webhook_event_id', 'serial_number'],
            [
                'organization_id',
                'smartolt_onu_id',
                'onu_number',
                'port',
                'board',
                'olt_id',
                'actions',
                'pon_type',
                'external_id',
                'is_disabled',
                'onu_type_id',
                'last_seen_at',
                'new_location',
                'old_location',
                'first_seen_at',
                'onu_type_name',
                'pon_description',
                'event_occurred_at',
                'updated_at',
            ],
        );
    }

    private function nullableDateTime(?string $value): ?string
    {
        return $value !== null ? Carbon::parse($value)->toDateTimeString() : null;
    }

    private function nullableJson(mixed $value): ?string
    {
        return $value !== null ? json_encode($value, JSON_THROW_ON_ERROR) : null;
    }
}
