<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SmartOltApiClient;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OltController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;
        $settings = $organization?->settings ?? [];
        $config = $settings['olt-gateway'] ?? [];
        $provider = $config['provider'] ?? 'easytech';

        if ($provider === 'easytech') {
            return response()->json([
                'provider' => 'easytech',
                'olts' => [],
            ]);
        }

        if ($provider !== 'smartolt') {
            return response()->json(['message' => 'The configured OLT provider is not supported.'], 422);
        }

        $oltQuery = DB::table('smartolt_olts')
            ->where('organization_id', $organization->id);

        if (! $oltQuery->exists()) {
            return $this->refresh($request);
        }

        $olts = $oltQuery
            ->orderBy('name')
            ->get()
            ->map(fn ($olt) => [
                'id' => $olt->smartolt_olt_id,
                'name' => $olt->name,
                'model' => $olt->olt_hardware_version,
                'ip_address' => $olt->ip_address,
                'status' => $olt->subscription_expired === null
                    ? null
                    : ((bool) $olt->subscription_expired ? 'expired' : 'active'),
                'uptime' => $olt->uptime,
                'env_temp' => $olt->env_temp,
                'voltage' => $olt->voltage !== null ? (float) $olt->voltage : null,
                'voltage_read_at' => $olt->voltage_read_at,
                'power_state' => $olt->power_state,
            ])
            ->all();

        return response()->json([
            'provider' => 'smartolt',
            'olts' => $olts,
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;
        $settings = $organization?->settings ?? [];
        $config = $settings['olt-gateway'] ?? [];
        $provider = $config['provider'] ?? 'easytech';

        if ($provider === 'easytech') {
            return response()->json([
                'provider' => 'easytech',
                'olts' => [],
            ]);
        }

        if ($provider !== 'smartolt') {
            Log::error('OLT refresh failed because the configured provider is unsupported.', [
                'organization_id' => $organization?->id,
                'provider' => $provider,
            ]);

            return response()->json(['message' => 'The configured OLT provider is not supported.'], 422);
        }

        $credentials = $this->smartOltCredentials($config);
        if ($credentials instanceof JsonResponse) {
            Log::error('SmartOLT OLT refresh could not validate its credentials.', [
                'organization_id' => $organization?->id,
                'status' => $credentials->getStatusCode(),
                'message' => $credentials->getData(true)['message'] ?? 'Unknown credential error.',
            ]);

            return $credentials;
        }

        ['base_url' => $baseUrl, 'token' => $token] = $credentials;

        $response = $this->smartOltGet($baseUrl, $token, '/api/system/get_olts');
        if ($response instanceof JsonResponse) {
            Log::error('SmartOLT OLT list request failed.', [
                'organization_id' => $organization?->id,
                'endpoint' => '/api/system/get_olts',
                'status' => $response->getStatusCode(),
                'message' => $response->getData(true)['message'] ?? 'Unknown request error.',
            ]);

            return $response;
        }

        if (! $response->successful()) {
            Log::error('SmartOLT OLT list request returned an unsuccessful response.', [
                'organization_id' => $organization?->id,
                'endpoint' => '/api/system/get_olts',
                'status' => $response->status(),
            ]);

            $message = in_array($response->status(), [401, 403], true)
                ? 'SmartOLT rejected the request. Check the API token.'
                : 'SmartOLT returned an HTTP '.$response->status().' error.';

            return response()->json(['message' => $message], 502);
        }

        $payload = $response->json();
        logger()->info('SmartOLT OLT list response', ['payload' => $payload]);
        $oltRows = is_array($payload)
            ? ($payload['response'] ?? $payload['olts'] ?? null)
            : null;

        if (
            ! is_array($payload)
            || ($payload['response'] ?? true) === false
            || ! is_array($oltRows)
        ) {
            Log::error('SmartOLT returned an invalid OLT list response.', [
                'organization_id' => $organization?->id,
                'endpoint' => '/api/system/get_olts',
            ]);

            return response()->json([
                'message' => 'SmartOLT returned an invalid OLT list response.',
            ], 502);
        }

        $telemetryResponse = $this->smartOltGet($baseUrl, $token, '/api/olt/get_olts_uptime_and_env_temperature');
        if ($telemetryResponse instanceof JsonResponse) {
            Log::error('SmartOLT OLT telemetry request failed.', [
                'organization_id' => $organization?->id,
                'endpoint' => '/api/olt/get_olts_uptime_and_env_temperature',
                'status' => $telemetryResponse->getStatusCode(),
                'message' => $telemetryResponse->getData(true)['message'] ?? 'Unknown request error.',
            ]);

            return $telemetryResponse;
        }

        if (! $telemetryResponse->successful()) {
            Log::error('SmartOLT OLT telemetry request returned an unsuccessful response.', [
                'organization_id' => $organization?->id,
                'endpoint' => '/api/olt/get_olts_uptime_and_env_temperature',
                'status' => $telemetryResponse->status(),
            ]);

            return response()->json([
                'message' => 'SmartOLT could not retrieve OLT uptime and environment data.',
            ], 502);
        }

        $telemetryPayload = $telemetryResponse->json();
        logger()->info('SmartOLT OLT telemetry response', ['payload' => $telemetryPayload]);
        $telemetryRows = is_array($telemetryPayload)
            ? ($telemetryPayload['response'] ?? null)
            : null;

        if (
            ! is_array($telemetryPayload)
            || ($telemetryPayload['status'] ?? false) !== true
            || ! is_array($telemetryRows)
        ) {
            Log::error('SmartOLT returned an invalid OLT telemetry response.', [
                'organization_id' => $organization?->id,
                'endpoint' => '/api/olt/get_olts_uptime_and_env_temperature',
            ]);

            return response()->json([
                'message' => 'SmartOLT returned an invalid OLT uptime and environment response.',
            ], 502);
        }

        $telemetryByOltId = collect($telemetryRows)
            ->filter(fn ($row) => is_array($row) && isset($row['olt_id']))
            ->keyBy(fn (array $row) => (string) $row['olt_id']);

        $now = now();
        $oltRecords = collect($oltRows)
            ->filter(fn ($olt) => is_array($olt))
            ->map(function (array $olt, int|string $index) use ($telemetryByOltId): array {
                $fallbackIndex = $index + 1;
                $oltId = (string) ($olt['id'] ?? $olt['olt_id'] ?? '');
                $telemetry = $telemetryByOltId->get($oltId, []);
                $model = $olt['olt_hardware_version'] ?? $olt['olt_type'] ?? $olt['model'] ?? null;
                $ipAddress = $olt['ip'] ?? $olt['olt_ip'] ?? $olt['ip_address'] ?? null;

                return [
                    'smartolt_olt_id' => $oltId,
                    'name' => (string) ($olt['name'] ?? $olt['olt_name'] ?? $olt['hostname'] ?? 'OLT '.$fallbackIndex),
                    'olt_hardware_version' => $model !== null ? (string) $model : null,
                    'ip_address' => $ipAddress !== null ? (string) $ipAddress : null,
                    'telnet_port' => isset($olt['telnet_port']) && is_numeric($olt['telnet_port'])
                        ? (int) $olt['telnet_port']
                        : null,
                    'snmp_port' => isset($olt['snmp_port']) && is_numeric($olt['snmp_port'])
                        ? (int) $olt['snmp_port']
                        : null,
                    'olt_type' => isset($olt['olt_type']) ? (string) $olt['olt_type'] : null,
                    'subscription_expired' => is_bool($olt['subscription_expired'] ?? null)
                        ? $olt['subscription_expired']
                        : null,
                    'uptime' => isset($telemetry['uptime']) ? (string) $telemetry['uptime'] : null,
                    'env_temp' => isset($telemetry['env_temp']) ? (string) $telemetry['env_temp'] : null,
                    'voltage' => is_numeric($telemetry['voltage'] ?? null) ? (float) $telemetry['voltage'] : null,
                    'voltage_read_at' => isset($telemetry['voltage_read_at']) ? (string) $telemetry['voltage_read_at'] : null,
                    'power_state' => isset($telemetry['power_state']) ? (string) $telemetry['power_state'] : null,
                ];
            })
            ->values()
            ->map(fn (array $record) => [
                ...$record,
                'organization_id' => $organization->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        $recordsToPersist = $oltRecords
            ->filter(fn (array $record) => $record['smartolt_olt_id'] !== '')
            ->values();

        if ($recordsToPersist->isNotEmpty()) {
            DB::table('smartolt_olts')->upsert(
                $recordsToPersist->all(),
                ['organization_id', 'smartolt_olt_id'],
                [
                    'name',
                    'olt_hardware_version',
                    'ip_address',
                    'telnet_port',
                    'snmp_port',
                    'olt_type',
                    'subscription_expired',
                    'uptime',
                    'env_temp',
                    'voltage',
                    'voltage_read_at',
                    'power_state',
                    'updated_at',
                ],
            );
        }

        $olts = $oltRecords
            ->map(fn (array $record) => [
                'id' => $record['smartolt_olt_id'],
                'name' => $record['name'],
                'model' => $record['olt_hardware_version'],
                'ip_address' => $record['ip_address'],
                'status' => match ($record['subscription_expired']) {
                    true => 'expired',
                    false => 'active',
                    default => null,
                },
                'uptime' => $record['uptime'],
                'env_temp' => $record['env_temp'],
                'voltage' => $record['voltage'],
                'voltage_read_at' => $record['voltage_read_at'],
                'power_state' => $record['power_state'],
            ])
            ->all();

        return response()->json([
            'provider' => 'smartolt',
            'olts' => $olts,
        ]);
    }

    private function smartOltCredentials(array $config): array|JsonResponse
    {
        return app(SmartOltApiClient::class)->credentials($config);
    }

    private function smartOltGet(string $baseUrl, string $token, string $endpoint): Response|JsonResponse
    {
        return app(SmartOltApiClient::class)->get($baseUrl, $token, $endpoint);
    }
}
