<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

class SmartOltApiClient
{
    public function credentials(array $config): array|JsonResponse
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

    public function get(string $baseUrl, string $token, string $endpoint): Response|JsonResponse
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
