<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class OltController extends Controller
{
    public function index(Request $request)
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

        $credentials = $this->smartOltCredentials($config);
        if ($credentials instanceof JsonResponse) {
            return $credentials;
        }

        ['base_url' => $baseUrl, 'token' => $token] = $credentials;

        $response = $this->smartOltGet($baseUrl, $token, '/api/system/get_olts');
        if ($response instanceof JsonResponse) {
            return $response;
        }

        if (! $response->successful()) {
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
            return response()->json([
                'message' => 'SmartOLT returned an invalid OLT list response.',
            ], 502);
        }

        $telemetryResponse = $this->smartOltGet($baseUrl, $token, '/api/olt/get_olts_uptime_and_env_temperature');
        if ($telemetryResponse instanceof JsonResponse) {
            return $telemetryResponse;
        }

        if (! $telemetryResponse->successful()) {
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
            return response()->json([
                'message' => 'SmartOLT returned an invalid OLT uptime and environment response.',
            ], 502);
        }

        $telemetryByOltId = collect($telemetryRows)
            ->filter(fn ($row) => is_array($row) && isset($row['olt_id']))
            ->keyBy(fn (array $row) => (string) $row['olt_id']);

        $olts = collect($oltRows)
            ->filter(fn ($olt) => is_array($olt))
            ->map(function (array $olt, int|string $index) use ($telemetryByOltId): array {
                $fallbackIndex = $index + 1;
                $oltId = (string) ($olt['id'] ?? $olt['olt_id'] ?? '');
                $telemetry = $telemetryByOltId->get($oltId, []);
                $model = $olt['olt_hardware_version'] ?? $olt['olt_type'] ?? $olt['model'] ?? null;
                $ipAddress = $olt['ip'] ?? $olt['olt_ip'] ?? $olt['ip_address'] ?? null;

                return [
                    'id' => $oltId,
                    'name' => (string) ($olt['name'] ?? $olt['olt_name'] ?? $olt['hostname'] ?? 'OLT '.$fallbackIndex),
                    'model' => $model !== null ? (string) $model : null,
                    'ip_address' => $ipAddress !== null ? (string) $ipAddress : null,
                    'status' => match ($olt['subscription_expired'] ?? null) {
                        true => 'expired',
                        false => 'active',
                        default => null,
                    },
                    'uptime' => isset($telemetry['uptime']) ? (string) $telemetry['uptime'] : null,
                    'env_temp' => isset($telemetry['env_temp']) ? (string) $telemetry['env_temp'] : null,
                    'voltage' => is_numeric($telemetry['voltage'] ?? null) ? (float) $telemetry['voltage'] : null,
                    'voltage_read_at' => isset($telemetry['voltage_read_at']) ? (string) $telemetry['voltage_read_at'] : null,
                    'power_state' => isset($telemetry['power_state']) ? (string) $telemetry['power_state'] : null,
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'provider' => 'smartolt',
            'olts' => $olts,
        ]);
    }

    public function onus(Request $request): JsonResponse
    {
        $organization = $request->user()->organization;
        $settings = $organization?->settings ?? [];
        $config = $settings['olt-gateway'] ?? [];
        $provider = $config['provider'] ?? 'easytech';

        if ($provider === 'easytech') {
            return response()->json([
                'provider' => 'easytech',
                'onus' => [],
            ]);
        }

        if ($provider !== 'smartolt') {
            return response()->json(['message' => 'The configured OLT provider is not supported.'], 422);
        }

        $credentials = $this->smartOltCredentials($config);
        if ($credentials instanceof JsonResponse) {
            return $credentials;
        }

        ['base_url' => $baseUrl, 'token' => $token] = $credentials;

        $response = $this->smartOltGet($baseUrl, $token, '/api/onu/get_onus_statuses');
        if ($response instanceof JsonResponse) {
            return $response;
        }

        if (! $response->successful()) {
            $message = in_array($response->status(), [401, 403], true)
                ? 'SmartOLT rejected the request. Check the API token.'
                : 'SmartOLT returned an HTTP '.$response->status().' error.';

            return response()->json(['message' => $message], 502);
        }

        $payload = $response->json();
        $onuRows = is_array($payload)
            ? ($payload['response'] ?? null)
            : null;

        if (
            ! is_array($payload)
            || ($payload['status'] ?? false) !== true
            || ! is_array($onuRows)
        ) {
            return response()->json([
                'message' => 'SmartOLT returned an invalid ONU status response.',
            ], 502);
        }

        $onus = collect($onuRows)
            ->filter(fn ($onu) => is_array($onu))
            ->map(function (array $onu, int|string $index): array {
                $fallbackIndex = $index + 1;
                $externalId = $this->optionalString($onu, 'unique_external_id');
                $serialNumber = $this->optionalString($onu, 'sn');

                return [
                    'id' => (string) ($externalId ?? $serialNumber ?? $fallbackIndex),
                    'external_id' => $externalId,
                    'serial_number' => $serialNumber,
                    'name' => $this->optionalString($onu, 'name') ?? 'ONU '.$fallbackIndex,
                    'olt_id' => $this->optionalString($onu, 'olt_id'),
                    'board' => $this->optionalString($onu, 'board'),
                    'port' => $this->optionalString($onu, 'port'),
                    'onu_number' => $this->optionalString($onu, 'onu'),
                    'zone_id' => $this->optionalString($onu, 'zone_id'),
                    'address' => $this->optionalString($onu, 'address'),
                    'contact' => $this->optionalString($onu, 'contact'),
                    'odb_id' => $this->optionalString($onu, 'odb_id'),
                    'status' => $this->optionalString($onu, 'status'),
                    'last_status_change' => $this->optionalString($onu, 'last_status_change'),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'provider' => 'smartolt',
            'onus' => $onus,
        ]);
    }

    private function smartOltCredentials(array $config): array|JsonResponse
    {
        $baseUrl = trim((string) ($config['smartolt_api_url'] ?? ''));
        $token = trim((string) ($config['smartolt_api_token'] ?? ''));

        if ($baseUrl === '' || $token === '') {
            return response()->json([
                'message' => 'Configure the SmartOLT API URL and token in OLT Gateway settings.',
            ], 422);
        }

        $urlParts = parse_url($baseUrl);
        if (! is_array($urlParts) || ! filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            return response()->json([
                'message' => 'The SmartOLT URL must be an HTTPS SmartOLT account URL.',
            ], 422);
        }

        $host = strtolower($urlParts['host'] ?? '');
        $isSmartOltHost = $host === 'smartolt.com' || str_ends_with($host, '.smartolt.com');
        $hasUnsupportedUrlParts = isset($urlParts['user'])
            || isset($urlParts['pass'])
            || isset($urlParts['query'])
            || isset($urlParts['fragment'])
            || (isset($urlParts['path']) && ! in_array($urlParts['path'], ['', '/'], true))
            || (isset($urlParts['port']) && $urlParts['port'] !== 443);

        if (
            ($urlParts['scheme'] ?? '') !== 'https'
            || ! $isSmartOltHost
            || $hasUnsupportedUrlParts
        ) {
            return response()->json([
                'message' => 'The SmartOLT URL must be an HTTPS SmartOLT account URL.',
            ], 422);
        }

        return [
            'base_url' => $baseUrl,
            'token' => $token,
        ];
    }

    private function optionalString(array $values, string $key): ?string
    {
        if (! isset($values[$key]) || ! is_scalar($values[$key])) {
            return null;
        }

        $value = trim((string) $values[$key]);

        return $value !== '' ? $value : null;
    }

    private function smartOltGet(string $baseUrl, string $token, string $endpoint): Response|JsonResponse
    {
        try {
            return Http::withHeaders(['X-Token' => $token])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->get(rtrim($baseUrl, '/').$endpoint);
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'Could not connect to SmartOLT. Check the URL and try again.',
            ], 502);
        }
    }
}
