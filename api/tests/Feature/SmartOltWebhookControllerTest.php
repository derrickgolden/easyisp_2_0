<?php

namespace Tests\Feature;

use App\Jobs\ProcessSmartOltWebhookEvent;
use App\Models\Organization;
use App\Models\SmartOltWebhookEvent;
use App\Services\OnuSignalReadingHandler;
use App\Services\OnuStatusChangedHandler;
use App\Services\OnuUpdatedHandler;
use App\Services\UnconfiguredOnuDetectedHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SmartOltWebhookControllerTest extends TestCase
{
    private string $signingSecret = 'whsec_'.'dGVzdC1zaWduaW5nLWtleQ==';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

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

        Schema::create('smartolt_unconfigured_onus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('webhook_event_id');
            $table->string('smartolt_onu_id', 100)->nullable();
            $table->string('serial_number', 100)->nullable();
            $table->string('onu_number', 32)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->unsignedInteger('board')->nullable();
            $table->string('olt_id', 100)->nullable();
            $table->json('actions')->nullable();
            $table->string('pon_type', 32)->nullable();
            $table->string('external_id', 100)->nullable();
            $table->boolean('is_disabled')->nullable();
            $table->unsignedBigInteger('onu_type_id')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->json('new_location')->nullable();
            $table->json('old_location')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->string('onu_type_name')->nullable();
            $table->text('pon_description')->nullable();
            $table->timestamp('event_occurred_at')->nullable();
            $table->timestamps();
            $table->unique(['webhook_event_id', 'serial_number'], 'smartolt_unconfigured_event_serial_unique');
        });

        Schema::create('smartolt_onus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('unique_external_id', 100)->nullable();
            $table->string('sn', 100)->nullable();
            $table->string('olt_id', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('board', 32)->nullable();
            $table->string('port', 32)->nullable();
            $table->string('onu_number', 32)->nullable();
            $table->string('catv', 32)->nullable();
            $table->string('dns1', 45)->nullable();
            $table->string('dns2', 45)->nullable();
            $table->string('mode', 64)->nullable();
            $table->text('address')->nullable();
            $table->string('contact')->nullable();
            $table->string('zone_id', 100)->nullable();
            $table->string('odb_name')->nullable();
            $table->string('olt_name')->nullable();
            $table->text('password')->nullable();
            $table->string('pon_type', 32)->nullable();
            $table->string('pppoe_username')->nullable();
            $table->string('wan_mode', 100)->nullable();
            $table->string('zone_name')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('subnet_mask', 45)->nullable();
            $table->string('onu_type_id', 100)->nullable();
            $table->string('onu_type_name')->nullable();
            $table->string('default_gateway', 45)->nullable();
            $table->string('status', 32)->nullable();
            $table->string('admin_status', 32)->nullable();
            $table->dateTime('authorization_date')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->decimal('rx_1310', 8, 2)->nullable();
            $table->decimal('rx_1490', 8, 2)->nullable();
            $table->string('signal_quality', 32)->nullable();
            $table->timestamp('signal_updated_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'unique_external_id']);
            $table->unique(['organization_id', 'sn']);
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

    public function test_it_registers_unconfigured_onus_and_deduplicates_webhook_retries(): void
    {
        $this->withoutMiddleware();
        Http::fake();

        $organization = Organization::firstOrFail();
        $organization->settings = [
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
                'smartolt_webhook_secret' => $this->signingSecret,
            ],
        ];
        $organization->save();

        $payload = [
            'type' => 'onu.unconfigured_detected',
            'timestamp' => '2026-12-08T14:26:55Z',
            'data' => [
                'onus' => [[
                    'id' => 0,
                    'sn' => 'RTEGC236ACAE',
                    'onu' => '0',
                    'port' => 11,
                    'board' => 1,
                    'olt_id' => '1',
                    'actions' => ['authorize'],
                    'pon_type' => 'gpon',
                    'external_id' => null,
                    'is_disabled' => 0,
                    'onu_type_id' => 0,
                    'last_seen_at' => '2026-12-08 17:26:53',
                    'new_location' => null,
                    'old_location' => null,
                    'first_seen_at' => '2026-12-08 17:26:53',
                    'onu_type_name' => 'F670LV9.0',
                    'pon_description' => '',
                ]],
            ],
        ];

        $this->postSignedEvent($payload, 'smartolt-unconfigured-event-1')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => false]);

        Queue::assertPushed(ProcessSmartOltWebhookEvent::class, function (ProcessSmartOltWebhookEvent $job): bool {
            return $job->eventId === 1;
        });

        (new ProcessSmartOltWebhookEvent(1))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->postSignedEvent($payload, 'smartolt-unconfigured-event-1')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => true]);

        $this->assertDatabaseCount('smartolt_webhook_events', 1);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'event_id' => 'smartolt-unconfigured-event-1',
            'processing_status' => 'processed',
        ]);
        $this->assertDatabaseCount('smartolt_unconfigured_onus', 1);
        Http::assertNothingSent();
        $this->assertDatabaseHas('smartolt_unconfigured_onus', [
            'organization_id' => 1,
            'webhook_event_id' => 1,
            'smartolt_onu_id' => '0',
            'serial_number' => 'RTEGC236ACAE',
            'onu_number' => '0',
            'port' => 11,
            'board' => 1,
            'olt_id' => '1',
            'actions' => '["authorize"]',
            'pon_type' => 'gpon',
            'is_disabled' => false,
            'onu_type_id' => 0,
            'onu_type_name' => 'F670LV9.0',
            'pon_description' => '',
        ]);
    }

    public function test_it_fetches_and_persists_missing_onu_details_from_an_event(): void
    {
        $this->withoutMiddleware();

        $organization = Organization::firstOrFail();
        $organization->settings = [
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
                'smartolt_webhook_secret' => $this->signingSecret,
            ],
        ];
        $organization->save();

        Http::fake([
            'https://isp.smartolt.com/api/onu/get_onu_details/external-123' => Http::response([
                'status' => true,
                'onu' => [
                    'unique_external_id' => 'external-123',
                    'sn' => 'RTEGC5EB2F41',
                    'name' => 'Fetched ONU',
                    'status' => 'Online',
                    'onu' => '4',
                ],
            ]),
        ]);

        $payload = [
            'type' => 'onu.status_changed',
            'timestamp' => '2026-12-08T14:26:55Z',
            'data' => [
                'onus' => [[
                    'unique_external_id' => 'external-123',
                    'sn' => 'RTEGC5EB2F41',
                    'status' => 'Online',
                    'last_status_change' => '2026-12-08T14:26:55Z',
                ]],
            ],
        ];

        $this->postSignedEvent($payload, 'missing-onu-details-event')->assertOk();

        $event = SmartOltWebhookEvent::where('event_id', 'missing-onu-details-event')->firstOrFail();
        (new ProcessSmartOltWebhookEvent($event->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'organization_id' => 1,
            'unique_external_id' => 'external-123',
            'sn' => 'RTEGC5EB2F41',
            'name' => 'Fetched ONU',
            'status' => 'Online',
        ]);
        Http::assertSent(fn ($request) => $request->url() === 'https://isp.smartolt.com/api/onu/get_onu_details/external-123');
    }

    public function test_it_releases_missing_onu_enrichment_when_smartolt_returns_429(): void
    {
        $this->withoutMiddleware();

        $organization = Organization::firstOrFail();
        $organization->settings = [
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
                'smartolt_webhook_secret' => $this->signingSecret,
            ],
        ];
        $organization->save();

        Http::fake([
            'https://isp.smartolt.com/api/onu/get_onu_details/external-429' => Http::response(
                ['status' => false],
                429,
                ['Retry-After' => '125'],
            ),
        ]);

        $payload = [
            'type' => 'onu.status_changed',
            'timestamp' => '2026-12-08T14:26:55Z',
            'data' => [
                'onus' => [[
                    'unique_external_id' => 'external-429',
                    'status' => 'Online',
                ]],
            ],
        ];

        $this->postSignedEvent($payload, 'rate-limited-onu-details-event')->assertOk();

        $event = SmartOltWebhookEvent::where('event_id', 'rate-limited-onu-details-event')->firstOrFail();
        (new ProcessSmartOltWebhookEvent($event->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_webhook_events', [
            'event_id' => 'rate-limited-onu-details-event',
            'processing_status' => 'pending',
            'processed_at' => null,
        ]);
        $this->assertDatabaseMissing('smartolt_onus', [
            'organization_id' => 1,
            'unique_external_id' => 'external-429',
        ]);
    }

    public function test_it_applies_only_newer_onu_status_changed_events_to_existing_records(): void
    {
        DB::table('smartolt_onus')->insert([
            'organization_id' => 1,
            'unique_external_id' => 'HWTC00F99C09',
            'sn' => 'HWTC00F99C09',
            'status' => 'Offline',
            'status_changed_at' => '2026-12-12 16:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $newerEvent = SmartOltWebhookEvent::create([
            'organization_id' => 1,
            'event_id' => 'status-newer',
            'event_type' => 'onu.status_changed',
            'payload' => [
                'type' => 'onu.status_changed',
                'timestamp' => '2026-12-12T13:19:16Z',
                'data' => [
                    'onus' => [[
                        'unique_external_id' => 'HWTC00F99C09',
                        'sn' => 'HWTC00F99C09',
                        'status' => 'Online',
                        'last_status_change' => '2026-12-12 16:19:10.380117',
                    ]],
                ],
            ],
            'received_at' => '2026-12-12 13:19:18',
            'processing_status' => 'pending',
        ]);

        (new ProcessSmartOltWebhookEvent($newerEvent->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'organization_id' => 1,
            'unique_external_id' => 'HWTC00F99C09',
            'status' => 'Online',
            'status_changed_at' => '2026-12-12 16:19:10',
        ]);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'id' => $newerEvent->id,
            'processing_status' => 'processed',
        ]);

        $olderEvent = SmartOltWebhookEvent::create([
            'organization_id' => 1,
            'event_id' => 'status-older',
            'event_type' => 'onu.status_changed',
            'payload' => [
                'type' => 'onu.status_changed',
                'timestamp' => '2026-12-12T13:10:00Z',
                'data' => [
                    'onus' => [[
                        'unique_external_id' => 'HWTC00F99C09',
                        'sn' => 'HWTC00F99C09',
                        'status' => 'Offline',
                        'last_status_change' => '2026-12-12 16:10:00',
                    ]],
                ],
            ],
            'received_at' => '2026-12-12 13:20:00',
            'processing_status' => 'pending',
        ]);

        (new ProcessSmartOltWebhookEvent($olderEvent->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'organization_id' => 1,
            'unique_external_id' => 'HWTC00F99C09',
            'status' => 'Online',
            'status_changed_at' => '2026-12-12 16:19:10',
        ]);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'id' => $olderEvent->id,
            'processing_status' => 'processed',
        ]);
    }

    public function test_it_updates_stored_onu_signal_details_from_signal_reading_events(): void
    {
        $this->withoutMiddleware();

        DB::table('smartolt_onus')->insert([
            [
                'organization_id' => 1,
                'unique_external_id' => 'ZTEGCE680394',
                'sn' => 'ZTEGCE680394',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'organization_id' => 1,
                'unique_external_id' => 'HWTC54E90B90',
                'sn' => 'HWTC54E90B90',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $payload = [
            'type' => 'onu.signal_reading',
            'data' => [
                'onus' => [
                    [
                        'sn' => 'ZTEGCE680394',
                        'onu' => '0',
                        'band' => 'Very good',
                        'name' => 'Kamau-Miriam Bridge',
                        'port' => '15',
                        'board' => '1',
                        'olt_id' => '1',
                        'rx1310' => -9.27,
                        'reading_at' => '2026-12-12 14:27:57',
                        'unique_external_id' => 'ZTEGCE680394',
                    ],
                    [
                        'sn' => 'HWTC54E90B90',
                        'onu' => '0',
                        'band' => 'Very good',
                        'name' => 'Westgate Bridge',
                        'port' => '14',
                        'board' => '1',
                        'olt_id' => '1',
                        'rx1310' => -10.31,
                        'reading_at' => '2026-12-12 14:27:57',
                        'unique_external_id' => 'HWTC54E90B90',
                    ],
                ],
            ],
        ];

        $this->postSignedEvent($payload, 'signal-reading-event')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => false]);

        $event = SmartOltWebhookEvent::where('event_id', 'signal-reading-event')->firstOrFail();
        (new ProcessSmartOltWebhookEvent($event->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'sn' => 'ZTEGCE680394',
            'name' => 'Kamau-Miriam Bridge',
            'olt_id' => '1',
            'board' => '1',
            'port' => '15',
            'onu_number' => '0',
            'rx_1310' => -9.27,
            'signal_quality' => 'Very good',
            'signal_updated_at' => '2026-12-12 14:27:57',
        ]);
        $this->assertDatabaseHas('smartolt_onus', [
            'sn' => 'HWTC54E90B90',
            'name' => 'Westgate Bridge',
            'port' => '14',
            'rx_1310' => -10.31,
            'signal_quality' => 'Very good',
        ]);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'id' => $event->id,
            'processing_status' => 'processed',
        ]);
    }

    public function test_it_updates_stored_onu_rx1490_from_rx1490_reading_events(): void
    {
        $this->withoutMiddleware();

        DB::table('smartolt_onus')->insert([
            'organization_id' => 1,
            'unique_external_id' => 'RTEGC5EB2F41',
            'sn' => 'RTEGC5EB2F41',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'data' => [
                'onus' => [[
                    'sn' => 'RTEGC5EB2F41',
                    'onu' => '2',
                    'name' => 'Abdinasir',
                    'port' => '15',
                    'board' => '1',
                    'olt_id' => '1',
                    'rx1490' => -10.27,
                    'reading_at' => '2026-12-12 16:03:01',
                    'unique_external_id' => 'RTEGC5EB2F41',
                ]],
            ],
            'type' => 'onu.rx1490_reading',
            'timestamp' => '2026-12-12T13:03:03Z',
        ];

        $this->postSignedEvent($payload, 'rx1490-reading-event')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => false]);

        $event = SmartOltWebhookEvent::where('event_id', 'rx1490-reading-event')->firstOrFail();
        (new ProcessSmartOltWebhookEvent($event->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'sn' => 'RTEGC5EB2F41',
            'name' => 'Abdinasir',
            'olt_id' => '1',
            'board' => '1',
            'port' => '15',
            'onu_number' => '2',
            'rx_1490' => -10.27,
            'signal_updated_at' => '2026-12-12 16:03:01',
        ]);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'id' => $event->id,
            'processing_status' => 'processed',
        ]);
    }

    public function test_it_updates_stored_onu_fields_from_onu_updated_events(): void
    {
        $this->withoutMiddleware();

        DB::table('smartolt_onus')->insert([
            'organization_id' => 1,
            'unique_external_id' => 'RTEGC5EB2F41',
            'sn' => 'RTEGC5EB2F41',
            'status' => 'Online',
            'rx_1490' => -10.27,
            'ip_address' => '192.0.2.10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'data' => [
                'onus' => [[
                    'sn' => 'RTEGC5EB2F41',
                    'onu' => '2',
                    'catv' => 'Not supported by ONU-Type',
                    'dns1' => null,
                    'dns2' => null,
                    'mode' => 'Routing',
                    'name' => 'Abdinasir',
                    'port' => '15',
                    'board' => '1',
                    'olt_id' => '1',
                    'address' => 'Kamau Rooftop',
                    'contact' => '',
                    'zone_id' => '33',
                    'odb_name' => 'Kamau-Miriam',
                    'olt_name' => 'JAPTECH OLT',
                    'password' => '0724365232',
                    'pon_type' => 'gpon',
                    'username' => '0724365232',
                    'wan_mode' => 'PPPoE',
                    'zone_name' => 'Naivas-Allsops',
                    'ip_address' => null,
                    'onu_type_id' => '68',
                    'subnet_mask' => null,
                    'onu_type_name' => 'EG8145V5',
                    'default_gateway' => null,
                    'authorization_date' => '2026-12-12 16:02:53',
                    'unique_external_id' => 'RTEGC5EB2F41',
                    'administrative_status' => 'Enabled',
                ]],
            ],
            'type' => 'onu.updated',
            'timestamp' => '2026-12-12T13:11:58Z',
        ];

        $this->postSignedEvent($payload, 'onu-updated-event')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => false]);

        $event = SmartOltWebhookEvent::where('event_id', 'onu-updated-event')->firstOrFail();
        (new ProcessSmartOltWebhookEvent($event->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'sn' => 'RTEGC5EB2F41',
            'onu_number' => '2',
            'catv' => 'Not supported by ONU-Type',
            'dns1' => null,
            'dns2' => null,
            'mode' => 'Routing',
            'name' => 'Abdinasir',
            'port' => '15',
            'board' => '1',
            'olt_id' => '1',
            'address' => 'Kamau Rooftop',
            'zone_id' => '33',
            'odb_name' => 'Kamau-Miriam',
            'olt_name' => 'JAPTECH OLT',
            'pon_type' => 'gpon',
            'pppoe_username' => '0724365232',
            'wan_mode' => 'PPPoE',
            'zone_name' => 'Naivas-Allsops',
            'ip_address' => null,
            'onu_type_id' => '68',
            'subnet_mask' => null,
            'onu_type_name' => 'EG8145V5',
            'default_gateway' => null,
            'authorization_date' => '2026-12-12 16:02:53',
            'admin_status' => 'Enabled',
            'status' => 'Online',
            'rx_1490' => -10.27,
        ]);

        $storedOnu = DB::table('smartolt_onus')->where('sn', 'RTEGC5EB2F41')->first();
        $this->assertSame('0724365232', Crypt::decryptString($storedOnu->password));
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'id' => $event->id,
            'processing_status' => 'processed',
        ]);
    }

    public function test_it_updates_signal_fields_from_signal_changed_events(): void
    {
        $this->withoutMiddleware();

        DB::table('smartolt_onus')->insert([
            'organization_id' => 1,
            'unique_external_id' => 'HWTC35623D12',
            'sn' => 'HWTC35623D12',
            'name' => 'Millicent Vaati',
            'onu_number' => '8',
            'olt_id' => '1',
            'board' => '1',
            'port' => '0',
            'rx_1310' => -24.21,
            'signal_quality' => 'Very good',
            'signal_updated_at' => '2026-12-12 22:27:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'data' => [
                'onus' => [[
                    'sn' => 'HWTC35623D12',
                    'onu' => '8',
                    'band' => 'Very good',
                    'name' => 'Millicent Vaati',
                    'port' => '0',
                    'board' => '1',
                    'delta' => 4.62,
                    'olt_id' => '1',
                    'rx1310' => -19.59,
                    'prev_band' => 'Very good',
                    'reading_at' => '2026-12-12 23:27:54',
                    'prev_rx1310' => -24.21,
                    'unique_external_id' => 'HWTC35623D12',
                ]],
            ],
            'type' => 'onu.signal_changed',
            'timestamp' => '2026-12-12T20:27:57Z',
        ];

        $this->postSignedEvent($payload, 'signal-changed-event')
            ->assertOk()
            ->assertJson(['status' => 'received', 'duplicate' => false]);

        $event = SmartOltWebhookEvent::where('event_id', 'signal-changed-event')->firstOrFail();
        (new ProcessSmartOltWebhookEvent($event->id))->handle(
            app(UnconfiguredOnuDetectedHandler::class),
            app(OnuStatusChangedHandler::class),
            app(OnuSignalReadingHandler::class),
            app(OnuUpdatedHandler::class),
        );

        $this->assertDatabaseHas('smartolt_onus', [
            'sn' => 'HWTC35623D12',
            'rx_1310' => -19.59,
            'signal_quality' => 'Very good',
            'signal_updated_at' => '2026-12-12 23:27:54',
        ]);
        $this->assertDatabaseHas('smartolt_webhook_events', [
            'id' => $event->id,
            'processing_status' => 'processed',
        ]);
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
