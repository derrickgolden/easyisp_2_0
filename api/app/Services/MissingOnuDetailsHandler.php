<?php

namespace App\Services;

use App\Exceptions\SmartOltRateLimitException;
use App\Models\SmartOltWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MissingOnuDetailsHandler
{
    public function __construct(private SmartOltApiClient $api) {}

    public function handle(SmartOltWebhookEvent $event): void
    {
        if ($event->event_type === 'onu.unconfigured_detected') {
            return;
        }

        $payload = $event->payload ?? [];
        $onus = data_get($payload, 'data.onus');

        if (! is_array($onus)) {
            return;
        }

        $organization = $event->organization;
        if ($organization === null) {
            return;
        }

        $config = data_get($organization->settings ?? [], 'olt-gateway', []);
        if (($config['provider'] ?? 'easytech') !== 'smartolt') {
            return;
        }

        $credentials = $this->api->credentials($config);
        if ($credentials instanceof JsonResponse) {
            Log::warning('SmartOLT ONU details enrichment could not validate credentials.', [
                'organization_id' => $event->organization_id,
                'event_id' => $event->event_id,
            ]);

            return;
        }

        foreach ($onus as $onu) {
            if (! is_array($onu)) {
                continue;
            }

            $externalId = $this->identifier(
                $onu['unique_external_id']
                    ?? $onu['onu_external_id']
                    ?? $onu['external_id']
                    ?? null,
            );
            $serialNumber = $this->identifier($onu['sn'] ?? $onu['serial_number'] ?? null);

            if ($externalId === null) {
                continue;
            }

            $existing = DB::table('smartolt_onus')
                ->where('organization_id', $event->organization_id)
                ->where(function ($query) use ($externalId, $serialNumber): void {
                    $query->where('unique_external_id', $externalId);
                    if ($serialNumber !== null) {
                        $query->orWhere('sn', $serialNumber);
                    }
                })
                ->lockForUpdate()
                ->first(['id']);

            if ($existing !== null) {
                continue;
            }

            $response = $this->api->get(
                $credentials['base_url'],
                $credentials['token'],
                '/api/onu/get_onu_details/'.rawurlencode($externalId),
            );

            if (! ($response instanceof JsonResponse) && $response->status() === 429) {
                throw new SmartOltRateLimitException(
                    $this->retryAfterSeconds($response->header('Retry-After')),
                );
            }

            if ($response instanceof JsonResponse || ! $response->successful()) {
                Log::warning('SmartOLT ONU details request failed for a webhook ONU.', [
                    'organization_id' => $event->organization_id,
                    'event_id' => $event->event_id,
                    'external_id' => $externalId,
                    'status' => $response instanceof JsonResponse ? $response->getStatusCode() : $response->status(),
                ]);

                continue;
            }

            $details = $this->extractDetails($response->json());
            if ($details === null) {
                Log::warning('SmartOLT returned invalid ONU details for a webhook ONU.', [
                    'organization_id' => $event->organization_id,
                    'event_id' => $event->event_id,
                    'external_id' => $externalId,
                ]);

                continue;
            }

            $details['unique_external_id'] ??= $externalId;
            $record = $this->mapDetails($details, $event->organization_id);
            $this->persist($record, $event->organization_id);
        }
    }

    public function ensureForOnu(SmartOltWebhookEvent $event, array $onu): bool
    {
        $externalId = $this->identifier(
            $onu['unique_external_id']
                ?? $onu['onu_external_id']
                ?? $onu['external_id']
                ?? null,
        );

        if ($externalId === null) {
            return false;
        }

        $existing = DB::table('smartolt_onus')
            ->where('organization_id', $event->organization_id)
            ->where('unique_external_id', $externalId)
            ->first(['id']);

        if ($existing !== null) {
            return true;
        }

        $organization = $event->organization;
        if ($organization === null) {
            return false;
        }

        $config = data_get($organization->settings ?? [], 'olt-gateway', []);
        if (($config['provider'] ?? 'easytech') !== 'smartolt') {
            return false;
        }

        $credentials = $this->api->credentials($config);
        if ($credentials instanceof JsonResponse) {
            Log::warning('SmartOLT ONU details enrichment could not validate credentials.', [
                'organization_id' => $event->organization_id,
                'event_id' => $event->event_id,
            ]);

            return false;
        }

        $response = $this->api->get(
            $credentials['base_url'],
            $credentials['token'],
            '/api/onu/get_onu_details/'.rawurlencode($externalId),
        );

        if (! ($response instanceof JsonResponse) && $response->status() === 429) {
            throw new SmartOltRateLimitException(
                $this->retryAfterSeconds($response->header('Retry-After')),
            );
        }

        if ($response instanceof JsonResponse || ! $response->successful()) {
            Log::warning('SmartOLT ONU details request failed for a webhook ONU.', [
                'organization_id' => $event->organization_id,
                'event_id' => $event->event_id,
                'external_id' => $externalId,
                'status' => $response instanceof JsonResponse ? $response->getStatusCode() : $response->status(),
            ]);

            return false;
        }

        $details = $this->extractDetails($response->json());
        if ($details === null) {
            Log::warning('SmartOLT returned invalid ONU details for a webhook ONU.', [
                'organization_id' => $event->organization_id,
                'event_id' => $event->event_id,
                'external_id' => $externalId,
            ]);

            return false;
        }

        $details['unique_external_id'] ??= $externalId;
        $record = $this->mapDetails($details, $event->organization_id);
        $this->persist($record, $event->organization_id);

        return DB::table('smartolt_onus')
            ->where('organization_id', $event->organization_id)
            ->where('unique_external_id', $externalId)
            ->exists();
    }

    private function extractDetails(mixed $payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        if (array_key_exists('status', $payload) && $payload['status'] === false) {
            return null;
        }

        if (
            array_key_exists('unique_external_id', $payload)
            || array_key_exists('sn', $payload)
        ) {
            return $payload;
        }

        $details = $payload['response']
            ?? $payload['onu_details']
            ?? $payload['onu']
            ?? $payload['onus']
            ?? null;

        if (is_array($details) && isset($details['onu_details']) && is_array($details['onu_details'])) {
            $details = $details['onu_details'];
        }

        if (is_array($details) && array_is_list($details)) {
            $details = $details[0] ?? null;
        }

        if (! is_array($details)) {
            return null;
        }

        if (isset($details['onu_details']) && is_array($details['onu_details'])) {
            $details = $details['onu_details'];
        }

        return $details;
    }

    private function mapDetails(array $onu, int $organizationId): array
    {
        $map = [
            'olt_id' => 'olt_id',
            'sn' => 'sn',
            'pon_type' => 'pon_type',
            'gpon_channel' => 'gpon_channel',
            'name' => 'name',
            'olt_name' => 'olt_name',
            'onu_type_id' => 'onu_type_id',
            'onu_type_name' => 'onu_type_name',
            'board' => 'board',
            'port' => 'port',
            'onu' => 'onu_number',
            'zone_id' => 'zone_id',
            'zone_name' => 'zone_name',
            'address' => 'address',
            'odb_name' => 'odb_name',
            'odb_port' => 'odb_port',
            'seal_number' => 'seal_number',
            'vlan' => 'vlan',
            'mode' => 'mode',
            'wan_mode' => 'wan_mode',
            'username' => 'pppoe_username',
            'ip_address' => 'ip_address',
            'subnet_mask' => 'subnet_mask',
            'default_gateway' => 'default_gateway',
            'dns1' => 'dns1',
            'dns2' => 'dns2',
            'mgmt_ip_mode' => 'mgmt_ip_mode',
            'mgmt_ip_address' => 'mgmt_ip_address',
            'mgmt_ip_subnet_mask' => 'mgmt_ip_subnet_mask',
            'mgmt_ip_default_gateway' => 'mgmt_ip_default_gateway',
            'mgmt_ip_dns1' => 'mgmt_ip_dns1',
            'mgmt_ip_dns2' => 'mgmt_ip_dns2',
            'mgmt_ip_service_port' => 'mgmt_ip_service_port',
            'mgmt_ip_vlan' => 'mgmt_ip_vlan',
            'mgmt_ip_cvlan' => 'mgmt_ip_cvlan',
            'mgmt_ip_svlan' => 'mgmt_ip_svlan',
            'mgmt_ip_tag_transform_mode' => 'mgmt_ip_tag_transform_mode',
            'custom_template_name' => 'custom_template_name',
            'tr069' => 'tr069',
            'tr069_profile' => 'tr069_profile',
            'tr069_device_id' => 'tr069_device_id',
            'catv' => 'catv',
            'status' => 'status',
            'administrative_status' => 'admin_status',
            'authorization_date' => 'authorization_date',
            'is_synced_after_import' => 'is_synced_after_import',
            'is_failed_resync_config' => 'is_failed_resync_config',
            'last_status_change' => 'status_changed_at',
            'signal' => 'signal_quality',
            'latitude' => 'latitude',
            'longitude' => 'longitude',
            'contact' => 'contact',
        ];

        $record = ['organization_id' => $organizationId];
        foreach ($map as $source => $column) {
            if (array_key_exists($source, $onu)) {
                $record[$column] = $this->optionalString($onu[$source]);
            }
        }

        $record['unique_external_id'] = $this->optionalString(
            $onu['unique_external_id'] ?? null,
        );

        foreach (['signal_1310' => 'rx_1310', 'signal_1490' => 'rx_1490'] as $source => $column) {
            if (array_key_exists($source, $onu)) {
                $record[$column] = $this->optionalDecimal($onu[$source]);
            }
        }

        foreach ([
            'service_ports',
            'ethernet_ports',
            'wifi_ports',
            'voip_ports',
        ] as $column) {
            if (array_key_exists($column, $onu) && is_array($onu[$column])) {
                $record[$column] = json_encode($onu[$column], JSON_UNESCAPED_SLASHES);
            }
        }

        if (array_key_exists('password', $onu) && $onu['password'] !== null) {
            $record['password'] = Crypt::encryptString((string) $onu['password']);
        }

        $preset = $onu['applied_configuration_preset'] ?? null;
        if (is_array($preset)) {
            foreach ([
                'preset_id',
                'preset_name',
                'is_reversible',
                'applied_at',
                'status',
            ] as $source) {
                if (array_key_exists($source, $preset)) {
                    $column = match ($source) {
                        'is_reversible' => 'preset_is_reversible',
                        'applied_at' => 'preset_applied_at',
                        'status' => 'preset_status',
                        default => $source,
                    };
                    $record[$column] = $source === 'is_reversible'
                        ? $this->optionalBoolean($preset[$source])
                        : $this->optionalString($preset[$source]);
                }
            }
        }

        if (
            array_key_exists('signal', $onu)
            || array_key_exists('signal_1310', $onu)
            || array_key_exists('signal_1490', $onu)
        ) {
            $record['signal_updated_at'] = now();
        }

        return $record;
    }

    private function persist(array $record, int $organizationId): void
    {
        DB::transaction(function () use ($record, $organizationId): void {
            $externalId = $record['unique_external_id'] ?? null;
            $serialNumber = $record['sn'] ?? null;
            $existing = null;

            if ($externalId !== null || $serialNumber !== null) {
                $existing = DB::table('smartolt_onus')
                    ->where('organization_id', $organizationId)
                    ->where(function ($query) use ($externalId, $serialNumber): void {
                        if ($externalId !== null) {
                            $query->where('unique_external_id', $externalId);
                        }
                        if ($serialNumber !== null) {
                            $method = $externalId !== null ? 'orWhere' : 'where';
                            $query->{$method}('sn', $serialNumber);
                        }
                    })
                    ->lockForUpdate()
                    ->first(['id']);
            }

            $record['updated_at'] = now();
            if ($existing !== null) {
                unset($record['organization_id']);
                DB::table('smartolt_onus')->where('id', $existing->id)->update($record);

                return;
            }

            $record['created_at'] = now();
            DB::table('smartolt_onus')->insert($record);
        });
    }

    private function retryAfterSeconds(?string $retryAfter): int
    {
        if ($retryAfter === null || trim($retryAfter) === '') {
            return 60;
        }

        $retryAfter = trim($retryAfter);
        if (ctype_digit($retryAfter)) {
            return min(max((int) $retryAfter, 1), 900);
        }

        try {
            $seconds = \Illuminate\Support\Carbon::parse($retryAfter)->getTimestamp() - time();

            return min(max($seconds, 1), 900);
        } catch (\Throwable) {
            return 60;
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

    private function optionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function optionalDecimal(mixed $value): ?string
    {
        return is_numeric($value) ? (string) $value : null;
    }

    private function optionalBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            return in_array((string) $value, ['1', 'true', 'yes', 'on'], true);
        }

        return null;
    }
}
