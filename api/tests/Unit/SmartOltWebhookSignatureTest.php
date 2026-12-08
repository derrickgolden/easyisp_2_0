<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\SmartOltWebhookController;
use Illuminate\Http\Request;
use ReflectionMethod;
use Tests\TestCase;

class SmartOltWebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_dGVzdC1zaWduaW5nLWtleQ==';

    public function test_it_accepts_a_valid_standard_webhooks_signature(): void
    {
        $body = '{"type":"onu.status_changed","data":[]}';
        $request = $this->signedRequest($body);

        $this->assertTrue($this->verify($request, $body));
    }

    public function test_it_rejects_invalid_and_expired_signatures(): void
    {
        $body = '{"type":"onu.status_changed","data":[]}';
        $invalidSignatureRequest = Request::create('/', 'POST', [], [], [], [
            'HTTP_WEBHOOK_ID' => 'event-1',
            'HTTP_WEBHOOK_TIMESTAMP' => (string) now()->timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,invalid',
        ]);
        $expiredSignatureRequest = $this->signedRequest($body, now()->subMinutes(6)->timestamp);

        $this->assertFalse($this->verify($invalidSignatureRequest, $body));
        $this->assertFalse($this->verify($expiredSignatureRequest, $body));
    }

    private function signedRequest(string $body, ?int $timestamp = null): Request
    {
        $eventId = 'event-1';
        $timestamp = (string) ($timestamp ?? now()->timestamp);
        $key = base64_decode(substr(self::SECRET, 6), true);
        $signature = 'v1,'.base64_encode(hash_hmac(
            'sha256',
            $eventId.'.'.$timestamp.'.'.$body,
            $key,
            true,
        ));

        return Request::create('/', 'POST', [], [], [], [
            'HTTP_WEBHOOK_ID' => $eventId,
            'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => $signature,
        ]);
    }

    private function verify(Request $request, string $body): bool
    {
        $method = new ReflectionMethod(SmartOltWebhookController::class, 'hasValidSignature');
        $method->setAccessible(true);

        return $method->invoke(new SmartOltWebhookController, $request, self::SECRET, $body);
    }
}
