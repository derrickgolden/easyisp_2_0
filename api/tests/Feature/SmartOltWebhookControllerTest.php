<?php

namespace Tests\Feature;

use App\Models\Organization;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SmartOltWebhookControllerTest extends TestCase
{
    private string $signingSecret = 'whsec_'.'dGVzdC1zaWduaW5nLWtleQ==';

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for webhook feature tests.');
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('callback_token')->unique()->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('smartolt_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('event_id', 100);
            $table->string('event_type', 64);
            $table->json('payload');
            $table->string('processing_status')->default('pending');
            $table->text('error_message')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->unique(['organization_id', 'event_id'], 'smartolt_webhook_dedup_unique');
        });

        Organization::create([
            'name' => 'Webhook Test Organization',
            'callback_token' => 'test-callback-token',
            'settings' => [
                'olt-gateway' => [
                    'smartolt_webhook_secret' => $this->signingSecret,
                ],
            ],
        ]);
    }

    public function test_it_stores_a_signed_event_and_deduplicates_retries(): void
    {
        $this->withoutMiddleware();

        $payload = [
            'type' => 'onu.status_changed',
            'data' => ['serial_number' => 'TEST123', 'status' => 'online'],
        ];

        $this->postSignedEvent($payload, 'smartolt-event-1')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => false]);

        $this->postSignedEvent($payload, 'smartolt-event-1')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => true]);

        $this->assertDatabaseCount('smartolt_webhook_events', 1);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'organization_id' => 1,
            'event_id' => 'smartolt-event-1',
            'event_type' => 'onu.status_changed',
            'processing_status' => 'pending',
        ]);
    }

    public function test_it_rejects_an_invalid_signature(): void
    {
        $this->withoutMiddleware();

        $response = $this->postSignedEvent(
            ['type' => 'onu.status_changed', 'data' => []],
            'smartolt-event-2',
            'v1,invalid',
        );

        $response->assertUnauthorized();
        $this->assertDatabaseCount('smartolt_webhook_events', 0);
    }

    private function postSignedEvent(array $payload, string $eventId, ?string $signatureOverride = null)
    {
        $rawPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signingKey = base64_decode(substr($this->signingSecret, 6), true);
        $signature = $signatureOverride ?? 'v1,'.base64_encode(hash_hmac(
            'sha256',
            $eventId.'.'.$timestamp.'.'.$rawPayload,
            $signingKey,
            true,
        ));

        return $this->call(
            'POST',
            '/api/smartolt/webhook/test-callback-token',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_WEBHOOK_ID' => $eventId,
                'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
                'HTTP_WEBHOOK_SIGNATURE' => $signature,
            ],
            $rawPayload,
        );
    }
}
