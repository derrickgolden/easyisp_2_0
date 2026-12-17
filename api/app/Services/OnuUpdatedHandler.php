<?php

namespace App\Services;

use App\Models\SmartOltWebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OnuUpdatedHandler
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
            'data.onus.*.onu' => ['nullable', 'string', 'max:32'],
            'data.onus.*.catv' => ['nullable', 'string', 'max:32'],
            'data.onus.*.dns1' => ['nullable', 'string', 'max:45'],
            'data.onus.*.dns2' => ['nullable', 'string', 'max:45'],
            'data.onus.*.mode' => ['nullable', 'string', 'max:64'],
            'data.onus.*.name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.port' => ['nullable', 'string', 'max:32'],
            'data.onus.*.board' => ['nullable', 'string', 'max:32'],
            'data.onus.*.olt_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.address' => ['nullable', 'string'],
            'data.onus.*.contact' => ['nullable', 'string', 'max:255'],
            'data.onus.*.zone_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.odb_name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.olt_name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.password' => ['nullable', 'string'],
            'data.onus.*.pon_type' => ['nullable', 'string', 'max:32'],
            'data.onus.*.username' => ['nullable', 'string', 'max:255'],
            'data.onus.*.wan_mode' => ['nullable', 'string', 'max:100'],
            'data.onus.*.zone_name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.ip_address' => ['nullable', 'ip'],
            'data.onus.*.subnet_mask' => ['nullable', 'string', 'max:45'],
            'data.onus.*.onu_type_id' => ['nullable', 'string', 'max:100'],
            'data.onus.*.onu_type_name' => ['nullable', 'string', 'max:255'],
            'data.onus.*.default_gateway' => ['nullable', 'ip'],
            'data.onus.*.authorization_date' => ['nullable', 'date'],
            'data.onus.*.administrative_status' => ['nullable', 'string', 'max:32'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        foreach ($payload['data']['onus'] as $onu) {
            $externalId = $this->identifier($onu['unique_external_id'] ?? null);
            $serialNumber = $this->identifier($onu['sn'] ?? null);

            if ($externalId === null && $serialNumber === null) {
                throw ValidationException::withMessages([
                    'data.onus' => 'Each ONU update must identify an ONU.',
                ]);
            }

            $query = DB::table('smartolt_onus')
                ->where('organization_id', $event->organization_id);

            if ($externalId !== null) {
                $query->where('unique_external_id', $externalId);
            } elseif ($serialNumber !== null) {
                $query->where('sn', $serialNumber);
            }

            $storedOnu = $query->lockForUpdate()->first(['id']);

            if ($storedOnu === null && $externalId !== null && $serialNumber !== null) {
                $storedOnu = DB::table('smartolt_onus')
                    ->where('organization_id', $event->organization_id)
                    ->where('sn', $serialNumber)
                    ->lockForUpdate()
                    ->first(['id']);
            }

            if ($storedOnu === null && $externalId !== null) {
                $this->missingOnuDetailsHandler->ensureForOnu($event, $onu);
                $storedOnu = DB::table('smartolt_onus')
                    ->where('organization_id', $event->organization_id)
                    ->where('unique_external_id', $externalId)
                    ->lockForUpdate()
                    ->first(['id']);
            }

            if ($storedOnu === null) {
                Log::warning('SmartOLT ONU update did not match a stored ONU.', [
                    'organization_id' => $event->organization_id,
                    'event_id' => $event->event_id,
                ]);

                continue;
            }

            $updates = ['updated_at' => now()];
            foreach ([
                'unique_external_id' => 'unique_external_id',
                'sn' => 'sn',
                'onu' => 'onu_number',
                'catv' => 'catv',
                'dns1' => 'dns1',
                'dns2' => 'dns2',
                'mode' => 'mode',
                'name' => 'name',
                'port' => 'port',
                'board' => 'board',
                'olt_id' => 'olt_id',
                'address' => 'address',
                'contact' => 'contact',
                'zone_id' => 'zone_id',
                'odb_name' => 'odb_name',
                'olt_name' => 'olt_name',
                'pon_type' => 'pon_type',
                'username' => 'pppoe_username',
                'wan_mode' => 'wan_mode',
                'zone_name' => 'zone_name',
                'ip_address' => 'ip_address',
                'subnet_mask' => 'subnet_mask',
                'onu_type_id' => 'onu_type_id',
                'onu_type_name' => 'onu_type_name',
                'default_gateway' => 'default_gateway',
                'authorization_date' => 'authorization_date',
                'administrative_status' => 'admin_status',
            ] as $source => $column) {
                if (! array_key_exists($source, $onu)) {
                    continue;
                }

                $value = $onu[$source];
                $updates[$column] = $source === 'authorization_date' && $value !== null
                    ? Carbon::parse($value, config('app.timezone'))
                        ->setTimezone(config('app.timezone'))
                        ->toDateTimeString()
                    : $value;
            }

            if (array_key_exists('password', $onu)) {
                $updates['password'] = $onu['password'] === null
                    ? null
                    : Crypt::encryptString($onu['password']);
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
