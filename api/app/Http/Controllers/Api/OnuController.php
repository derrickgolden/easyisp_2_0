<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SmartOltApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;

class OnuController extends Controller
{
    private const VOIP_FIELDS = [
        'voip_service',
        'voip_ip_mode',
        'voip_ip_address',
        'voip_ip_subnet_mask',
        'voip_ip_default_gateway',
        'voip_ip_dns1',
        'voip_ip_dns2',
        'voip_ip_service_port',
        'voip_ip_vlan',
        'voip_ip_cvlan',
        'voip_ip_svlan',
        'voip_ip_tag_transform_mode',
    ];

    private const IPTV_FIELDS = [
        'iptv',
        'iptv_service_port',
        'iptv_vlan',
        'iptv_cvlan',
        'iptv_svlan',
        'iptv_tag_transform_mode',
        'iptv_upload_speed',
        'iptv_download_speed',
        'iptv_allowed_macs',
        'iptv_filtered_macs',
    ];

    public function index(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;
        $config = ($organization?->settings ?? [])['olt-gateway'] ?? [];
        $provider = $config['provider'] ?? 'easytech';

        if ($provider === 'easytech') {
            return response()->json([
                'provider' => 'easytech',
                'onus' => [],
                'unconfigured_count' => 0,
            ]);
        }

        if ($provider !== 'smartolt') {
            return response()->json(['message' => 'The configured OLT provider is not supported.'], 422);
        }

        if ($organization === null) {
            return response()->json(['message' => 'An organization is required to load ONUs.'], 422);
        }

        return response()->json([
            'provider' => 'smartolt',
            'onus' => $this->storedOnus($organization->id),
            'unconfigured_count' => $this->unconfiguredOnuCount($organization->id),
        ]);
    }

    public function unconfigured(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;
        $config = ($organization?->settings ?? [])['olt-gateway'] ?? [];
        $provider = $config['provider'] ?? 'easytech';

        if ($provider === 'easytech') {
            return response()->json(['onus' => []]);
        }

        if ($provider !== 'smartolt') {
            return response()->json(['message' => 'The configured OLT provider is not supported.'], 422);
        }

        if ($organization === null) {
            return response()->json(['message' => 'An organization is required to load ONUs.'], 422);
        }

        $latestOnuIds = DB::table('smartolt_unconfigured_onus')
            ->where('organization_id', $organization->id)
            ->selectRaw('MAX(id)')
            ->groupBy('serial_number');

        return response()->json([
            'onus' => DB::table('smartolt_unconfigured_onus')
                ->whereIn('id', $latestOnuIds)
                ->orderBy('serial_number')
                ->get([
                    'id',
                    'serial_number',
                    'pon_type',
                    'onu_number',
                    'port',
                    'board',
                    'olt_id',
                    'onu_type_name',
                    'pon_description',
                    'last_seen_at',
                    'new_location',
                    'old_location',
                    'event_occurred_at',
                ]),
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;
        $config = ($organization?->settings ?? [])['olt-gateway'] ?? [];
        $provider = $config['provider'] ?? 'easytech';

        if ($provider === 'easytech') {
            return response()->json([
                'provider' => 'easytech',
                'onus' => [],
                'unconfigured_count' => 0,
            ]);
        }

        if ($provider !== 'smartolt') {
            Log::error('ONU refresh failed because the configured provider is unsupported.', [
                'organization_id' => $organization?->id,
                'provider' => $provider,
            ]);

            return response()->json(['message' => 'The configured OLT provider is not supported.'], 422);
        }

        if ($organization === null) {
            Log::error('ONU refresh failed because the user has no organization.');

            return response()->json(['message' => 'An organization is required to refresh ONUs.'], 422);
        }

        $api = app(SmartOltApiClient::class);
        $credentials = $api->credentials($config);
        if ($credentials instanceof JsonResponse) {
            Log::error('SmartOLT ONU refresh could not validate its credentials.', [
                'organization_id' => $organization->id,
                'status' => $credentials->getStatusCode(),
                'message' => $credentials->getData(true)['message'] ?? 'Unknown credential error.',
            ]);

            return $credentials;
        }

        ['base_url' => $baseUrl, 'token' => $token] = $credentials;

        $response = $api->get($baseUrl, $token, '/api/onu/get_all_onus_details');
        if ($response instanceof JsonResponse) {
            Log::error('SmartOLT ONU details request failed.', [
                'organization_id' => $organization->id,
                'endpoint' => '/api/onu/get_all_onus_details',
                'status' => $response->getStatusCode(),
                'message' => $response->getData(true)['message'] ?? 'Unknown request error.',
            ]);

            return $response;
        }

        Log::info('SmartOLT ONU details request completed.', [
            'organization_id' => $organization->id,
            'endpoint' => '/api/onu/get_all_onus_details',
            'response' => $this->sanitizeResponseForLogging($response->json()),
            'status' => $response->status(),
        ]);

        if (! $response->successful()) {
            Log::error('SmartOLT ONU details request returned an unsuccessful response.', [
                'organization_id' => $organization->id,
                'endpoint' => '/api/onu/get_all_onus_details',
                'status' => $response->status(),
            ]);

            if ($response->status() === 429) {
                return response()->json([
                    'message' => 'SmartOLT rate limit reached. Wait before refreshing again.',
                ], 429);
            }

            $message = in_array($response->status(), [401, 403], true)
                ? 'SmartOLT rejected the request. Check the API token.'
                : 'SmartOLT returned an HTTP '.$response->status().' error.';

            return response()->json(['message' => $message], 502);
        }

        $payload = $response->json();
        $extractedOnus = $this->extractOnuRows($payload);
        $onuRows = $extractedOnus['rows'];

        if ($onuRows === null) {
            Log::error('SmartOLT returned an invalid ONU details response.', [
                'organization_id' => $organization->id,
                'endpoint' => '/api/onu/get_all_onus_details',
                'reason' => $extractedOnus['reason'],
                'response_type' => get_debug_type($payload),
                'response_keys' => is_array($payload) ? array_keys($payload) : [],
                'status_type' => is_array($payload) ? get_debug_type($payload['status'] ?? null) : null,
                'response_sample' => $this->sanitizeResponseForLogging($payload),
            ]);

            return response()->json([
                'message' => 'SmartOLT returned an invalid ONU details response.',
            ], 502);
        }

        try {
            $records = array_map(
                fn (array $onu): array => $this->mapOnuDetails($onu, $organization->id),
                $onuRows,
            );
        } catch (InvalidArgumentException) {
            return response()->json([
                'message' => 'SmartOLT returned invalid ONU details.',
            ], 502);
        }

        $this->persistOnus($records, $organization->id);

        return response()->json([
            'provider' => 'smartolt',
            'onus' => $this->storedOnus($organization->id),
            'unconfigured_count' => $this->unconfiguredOnuCount($organization->id),
        ]);
    }

    private function unconfiguredOnuCount(int $organizationId): int
    {
        return DB::table('smartolt_unconfigured_onus')
            ->where('organization_id', $organizationId)
            ->distinct()
            ->count('serial_number');
    }

    /**
     * @return array{rows: ?array, reason: ?string}
     */
    private function extractOnuRows(mixed $payload): array
    {
        if (! is_array($payload)) {
            return ['rows' => null, 'reason' => 'response_is_not_an_object'];
        }

        if (array_key_exists('status', $payload) && $payload['status'] !== true) {
            return ['rows' => null, 'reason' => 'status_is_not_true'];
        }

        $rows = $payload['response'] ?? $payload['onu_details'] ?? $payload['onus'] ?? null;
        if (! is_array($rows)) {
            return ['rows' => null, 'reason' => 'onu_rows_are_missing_or_not_an_array'];
        }

        if (isset($rows['onu_details']) && is_array($rows['onu_details'])) {
            $rows = $rows['onu_details'];
        }

        if (array_key_exists('unique_external_id', $rows) || array_key_exists('sn', $rows)) {
            return ['rows' => [$rows], 'reason' => null];
        }

        if (! array_is_list($rows)) {
            return ['rows' => null, 'reason' => 'onu_rows_are_not_a_list'];
        }

        foreach ($rows as $index => $row) {
            if (is_array($row) && isset($row['onu_details']) && is_array($row['onu_details'])) {
                $rows[$index] = $row['onu_details'];
                $row = $rows[$index];
            }

            if (
                ! is_array($row)
                || (! array_key_exists('unique_external_id', $row) && ! array_key_exists('sn', $row))
            ) {
                return ['rows' => null, 'reason' => "onu_row_{$index}_is_missing_identity"];
            }
        }

        return ['rows' => $rows, 'reason' => null];
    }

    private function sanitizeResponseForLogging(mixed $value): mixed
    {
        $remainingNodes = 500;

        return $this->sanitizeResponseValue($value, $remainingNodes);
    }

    private function sanitizeResponseValue(
        mixed $value,
        int &$remainingNodes,
        string|int|null $key = null,
        int $depth = 0,
    ): mixed {
        if (
            is_string($key)
            && preg_match('/password|passphrase|\\bpwd\\b|token|secret|authorization|credential|username|phone|email|address|contact|external[_-]?id|serial|(^|_)sn($|_)|mac|latitude|longitude|(^|_)ip($|_)|(^|_)name($|_)/i', $key)
        ) {
            return '[REDACTED]';
        }

        if ($remainingNodes <= 0) {
            return '[TRUNCATED]';
        }
        $remainingNodes--;

        if ($depth >= 6) {
            return is_array($value) ? '[MAX_DEPTH]' : $value;
        }

        if (! is_array($value)) {
            return is_string($value) && strlen($value) > 256
                ? substr($value, 0, 256).'[TRUNCATED]'
                : $value;
        }

        $sanitized = [];
        foreach ($value as $itemKey => $item) {
            if ($remainingNodes <= 0) {
                $sanitized['__truncated_items'] = count($value) - count($sanitized);

                break;
            }

            $sanitized[$itemKey] = $this->sanitizeResponseValue(
                $item,
                $remainingNodes,
                $itemKey,
                $depth + 1,
            );
        }

        return $sanitized;
    }

    private function mapOnuDetails(array $onu, int $organizationId): array
    {
        $externalId = $this->optionalString($onu, 'unique_external_id');
        $serialNumber = $this->optionalString($onu, 'sn');

        if ($externalId === null && $serialNumber === null) {
            throw new InvalidArgumentException('SmartOLT ONU details are missing an identity.');
        }

        $servicePorts = $onu['service_ports'] ?? null;
        if ($servicePorts !== null && ! is_array($servicePorts)) {
            throw new InvalidArgumentException('SmartOLT returned invalid service ports.');
        }

        $firstServicePort = is_array($servicePorts) && isset($servicePorts[0]) && is_array($servicePorts[0])
            ? $servicePorts[0]
            : [];
        $preset = $onu['applied_configuration_preset'] ?? null;
        if ($preset !== null && ! is_array($preset)) {
            throw new InvalidArgumentException('SmartOLT returned an invalid configuration preset.');
        }
        $preset ??= [];

        $password = $this->optionalString($onu, 'password');
        $signalUpdatedAt = $this->optionalString($onu, 'signal') !== null
            || $this->optionalDecimal($onu, 'signal_1310') !== null
            || $this->optionalDecimal($onu, 'signal_1490') !== null
                ? now()
                : null;

        return [
            'organization_id' => $organizationId,
            'olt_id' => $this->optionalString($onu, 'olt_id'),
            'unique_external_id' => $externalId,
            'sn' => $serialNumber,
            'pon_type' => $this->optionalString($onu, 'pon_type'),
            'gpon_channel' => $this->optionalString($onu, 'gpon_channel'),
            'name' => $this->optionalString($onu, 'name'),
            'olt_name' => $this->optionalString($onu, 'olt_name'),
            'onu_type_id' => $this->optionalString($onu, 'onu_type_id'),
            'onu_type_name' => $this->optionalString($onu, 'onu_type_name'),
            'board' => $this->optionalString($onu, 'board'),
            'port' => $this->optionalString($onu, 'port'),
            'onu_number' => $this->optionalString($onu, 'onu'),
            'zone_id' => $this->optionalString($onu, 'zone_id'),
            'zone_name' => $this->optionalString($onu, 'zone_name'),
            'address' => $this->optionalString($onu, 'address'),
            'odb_name' => $this->optionalString($onu, 'odb_name'),
            'odb_port' => $this->optionalString($onu, 'odb_port'),
            'seal_number' => $this->optionalString($onu, 'seal_number'),
            'vlan' => $this->optionalString($onu, 'vlan') ?? $this->optionalString($firstServicePort, 'vlan'),
            'mode' => $this->optionalString($onu, 'mode'),
            'wan_mode' => $this->optionalString($onu, 'wan_mode'),
            'pppoe_username' => $this->optionalString($onu, 'username'),
            'ip_address' => $this->optionalString($onu, 'ip_address'),
            'subnet_mask' => $this->optionalString($onu, 'subnet_mask'),
            'default_gateway' => $this->optionalString($onu, 'default_gateway'),
            'dns1' => $this->optionalString($onu, 'dns1'),
            'dns2' => $this->optionalString($onu, 'dns2'),
            'password' => $password === null ? null : Crypt::encryptString($password),
            'mgmt_ip_mode' => $this->optionalString($onu, 'mgmt_ip_mode'),
            'mgmt_ip_address' => $this->optionalString($onu, 'mgmt_ip_address'),
            'mgmt_ip_subnet_mask' => $this->optionalString($onu, 'mgmt_ip_subnet_mask'),
            'mgmt_ip_default_gateway' => $this->optionalString($onu, 'mgmt_ip_default_gateway'),
            'mgmt_ip_dns1' => $this->optionalString($onu, 'mgmt_ip_dns1'),
            'mgmt_ip_dns2' => $this->optionalString($onu, 'mgmt_ip_dns2'),
            'mgmt_ip_service_port' => $this->optionalString($onu, 'mgmt_ip_service_port'),
            'mgmt_ip_vlan' => $this->optionalString($onu, 'mgmt_ip_vlan'),
            'mgmt_ip_cvlan' => $this->optionalString($onu, 'mgmt_ip_cvlan'),
            'mgmt_ip_svlan' => $this->optionalString($onu, 'mgmt_ip_svlan'),
            'mgmt_ip_tag_transform_mode' => $this->optionalString($onu, 'mgmt_ip_tag_transform_mode'),
            'voip' => $this->jsonObject($onu, self::VOIP_FIELDS),
            'iptv' => $this->jsonObject($onu, self::IPTV_FIELDS),
            'custom_template_name' => $this->optionalString($onu, 'custom_template_name'),
            'tr069' => $this->optionalString($onu, 'tr069'),
            'tr069_profile' => $this->optionalString($onu, 'tr069_profile'),
            'tr069_device_id' => $this->optionalString($onu, 'tr069_device_id'),
            'catv' => $this->optionalString($onu, 'catv'),
            'status' => $this->optionalString($onu, 'status'),
            'admin_status' => $this->optionalString($onu, 'administrative_status'),
            'authorization_date' => $this->optionalString($onu, 'authorization_date'),
            'is_synced_after_import' => $this->optionalBoolean($onu, 'is_synced_after_import'),
            'is_failed_resync_config' => $this->optionalBoolean($onu, 'is_failed_resync_config'),
            'status_changed_at' => $this->optionalString($onu, 'last_status_change'),
            'rx_1310' => $this->optionalDecimal($onu, 'signal_1310'),
            'rx_1490' => $this->optionalDecimal($onu, 'signal_1490'),
            'signal_quality' => $this->optionalString($onu, 'signal'),
            'latitude' => $this->optionalDecimal($onu, 'latitude'),
            'longitude' => $this->optionalDecimal($onu, 'longitude'),
            'contact' => $this->optionalString($onu, 'contact'),
            'signal_updated_at' => $signalUpdatedAt,
            'service_ports' => $this->jsonArray($onu, 'service_ports'),
            'ethernet_ports' => $this->jsonArray($onu, 'ethernet_ports'),
            'wifi_ports' => $this->jsonArray($onu, 'wifi_ports'),
            'voip_ports' => $this->jsonArray($onu, 'voip_ports'),
            'preset_id' => $this->optionalString($preset, 'preset_id'),
            'preset_name' => $this->optionalString($preset, 'preset_name'),
            'preset_is_reversible' => $this->optionalBoolean($preset, 'is_reversible'),
            'preset_applied_at' => $this->optionalString($preset, 'applied_at'),
            'preset_status' => $this->optionalString($preset, 'status'),
        ];
    }

    private function persistOnus(array $records, int $organizationId): void
    {
        DB::transaction(function () use ($records, $organizationId): void {
            foreach ($records as $record) {
                $query = DB::table('smartolt_onus')
                    ->where('organization_id', $organizationId)
                    ->where(function ($query) use ($record): void {
                        if ($record['unique_external_id'] !== null) {
                            $query->where('unique_external_id', $record['unique_external_id']);
                        }

                        if ($record['sn'] !== null) {
                            if ($record['unique_external_id'] !== null) {
                                $query->orWhere('sn', $record['sn']);
                            } else {
                                $query->where('sn', $record['sn']);
                            }
                        }
                    });
                $existing = $query->first(['id']);
                $now = now();
                $record['updated_at'] = $now;

                if ($existing !== null) {
                    unset($record['organization_id']);

                    DB::table('smartolt_onus')->where('id', $existing->id)->update($record);

                    continue;
                }

                $record['created_at'] = $now;
                DB::table('smartolt_onus')->insert($record);
            }
        });
    }

    private function storedOnus(int $organizationId): array
    {
        return DB::table('smartolt_onus as onus')
            ->where('onus.organization_id', $organizationId)
            ->orderBy('onus.name')
            ->orderBy('onus.id')
            ->get([
                'onus.id',
                'onus.unique_external_id',
                'onus.sn',
                'onus.name',
                'onus.onu_type_name',
                'onus.pon_type',
                'onus.gpon_channel',
                'onus.olt_id',
                'onus.olt_name',
                'onus.board',
                'onus.port',
                'onus.onu_number',
                'onus.zone_id',
                'onus.zone_name',
                'onus.address',
                'onus.contact',
                'onus.odb_name',
                'onus.odb_port',
                'onus.vlan',
                'onus.mode',
                'onus.wan_mode',
                'onus.pppoe_username',
                'onus.ip_address',
                'onus.status',
                'onus.admin_status',
                'onus.status_changed_at',
                'onus.signal_quality',
                'onus.rx_1310',
                'onus.rx_1490',
            ])
            ->map(function (object $onu): array {
                return [
                    'id' => (string) ($onu->unique_external_id ?? $onu->sn ?? $onu->id),
                    'external_id' => $onu->unique_external_id,
                    'serial_number' => $onu->sn,
                    'name' => $onu->name ?? 'ONU '.$onu->id,
                    'onu_type_name' => $onu->onu_type_name,
                    'pon_type' => $onu->pon_type,
                    'gpon_channel' => $onu->gpon_channel,
                    'olt_id' => $onu->olt_id,
                    'olt_name' => $onu->olt_name,
                    'board' => $onu->board,
                    'port' => $onu->port,
                    'onu_number' => $onu->onu_number,
                    'zone_id' => $onu->zone_id,
                    'zone_name' => $onu->zone_name,
                    'address' => $onu->address,
                    'contact' => $onu->contact,
                    'odb_name' => $onu->odb_name,
                    'odb_port' => $onu->odb_port,
                    'vlan' => $onu->vlan,
                    'mode' => $onu->mode,
                    'wan_mode' => $onu->wan_mode,
                    'pppoe_username' => $onu->pppoe_username,
                    'ip_address' => $onu->ip_address,
                    'status' => $onu->status,
                    'admin_status' => $onu->admin_status,
                    'status_changed_at' => $onu->status_changed_at,
                    'last_status_change' => $onu->status_changed_at,
                    'signal_quality' => $onu->signal_quality,
                    'rx_1310' => $onu->rx_1310,
                    'rx_1490' => $onu->rx_1490,
                    'odb_id' => null,
                ];
            })
            ->all();
    }

    private function optionalString(array $values, string $key): ?string
    {
        if (! isset($values[$key]) || ! is_scalar($values[$key])) {
            return null;
        }

        $value = trim((string) $values[$key]);

        return $value !== '' ? $value : null;
    }

    private function optionalDecimal(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_scalar($value) || ! is_numeric($value)) {
            throw new InvalidArgumentException('SmartOLT returned a non-numeric ONU value.');
        }

        return (string) $value;
    }

    private function optionalBoolean(array $values, string $key): ?bool
    {
        $value = $values[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolean === null) {
            throw new InvalidArgumentException('SmartOLT returned an invalid ONU boolean.');
        }

        return $boolean;
    }

    private function jsonArray(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('SmartOLT returned invalid ONU port data.');
        }

        return $this->encodeJson($value);
    }

    private function jsonObject(array $values, array $keys): ?string
    {
        $object = array_intersect_key($values, array_flip($keys));

        return $object === [] ? null : $this->encodeJson($object);
    }

    private function encodeJson(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('SmartOLT returned invalid ONU JSON data.', previous: $exception);
        }
    }
}
