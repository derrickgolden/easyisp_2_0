<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OnuController;
use App\Models\Organization;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OnuControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
    }

    private function prepareDatabase(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for ONU persistence tests.');
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');

        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
        });
        DB::table('organizations')->insert(['id' => 1]);

        (require database_path('migrations/2026_12_12_000000_create_smartolt_onus_table.php'))->up();

        Schema::create('smartolt_unconfigured_onus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('serial_number', 100)->nullable();
            $table->string('onu_number', 32)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->unsignedInteger('board')->nullable();
            $table->string('olt_id', 100)->nullable();
            $table->string('pon_type', 32)->nullable();
            $table->string('onu_type_name')->nullable();
            $table->text('pon_description')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->json('new_location')->nullable();
            $table->json('old_location')->nullable();
            $table->timestamp('event_occurred_at')->nullable();
        });
    }

    public function test_index_reads_cached_onus_without_calling_smartolt(): void
    {
        $this->prepareDatabase();

        DB::table('smartolt_onus')->insert([
            'organization_id' => 1,
            'unique_external_id' => 'cached-onu',
            'sn' => 'ZTE-CACHED',
            'name' => 'Cached ONU',
            'olt_id' => '53',
            'status' => 'Online',
            'smartolt_payload' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::fake();

        $response = (new OnuController)->index($this->requestWithSmartOltSettings());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Cached ONU', $response->getData(true)['onus'][0]['name']);
        $this->assertSame('53', $response->getData(true)['onus'][0]['olt_id']);
        Http::assertNothingSent();
    }

    public function test_index_returns_the_distinct_unconfigured_onu_count(): void
    {
        $this->prepareDatabase();
        DB::table('smartolt_unconfigured_onus')->insert([
            ['organization_id' => 1, 'serial_number' => 'ONU-A'],
            ['organization_id' => 1, 'serial_number' => 'ONU-A'],
            ['organization_id' => 1, 'serial_number' => 'ONU-B'],
            ['organization_id' => 2, 'serial_number' => 'ONU-C'],
        ]);

        $response = (new OnuController)->index($this->requestWithSmartOltSettings());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $response->getData(true)['unconfigured_count']);
    }

    public function test_unconfigured_returns_latest_distinct_onus_for_the_organization(): void
    {
        $this->prepareDatabase();
        DB::table('smartolt_unconfigured_onus')->insert([
            ['organization_id' => 1, 'serial_number' => 'ONU-A', 'onu_number' => '1'],
            [
                'organization_id' => 1,
                'serial_number' => 'ONU-A',
                'onu_number' => '2',
                'pon_type' => 'gpon',
                'new_location' => json_encode(['name' => 'New location']),
                'old_location' => json_encode(['name' => 'Old location']),
            ],
            ['organization_id' => 1, 'serial_number' => 'ONU-B', 'onu_number' => '3'],
            ['organization_id' => 2, 'serial_number' => 'ONU-C', 'onu_number' => '4'],
        ]);

        $response = (new OnuController)->unconfigured($this->requestWithSmartOltSettings());
        $onus = $response->getData(true)['onus'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(2, $onus);
        $this->assertSame(['ONU-A', 'ONU-B'], array_column($onus, 'serial_number'));
        $this->assertSame('2', $onus[0]['onu_number']);
        $this->assertSame('gpon', $onus[0]['pon_type']);
        $this->assertSame('{"name":"New location"}', $onus[0]['new_location']);
        $this->assertSame('{"name":"Old location"}', $onus[0]['old_location']);
    }

    public function test_refresh_fetches_and_upserts_smartolt_onu_details(): void
    {
        $this->prepareDatabase();

        Http::fake([
            'https://isp.smartolt.com/api/onu/get_all_onus_details' => Http::response([
                'page' => 1,
                'page_size' => 100,
                'total_items' => 1,
                'total_pages' => 1,
                'onus' => [[
                    'unique_external_id' => 'test2',
                    'pon_type' => 'gpon',
                    'gpon_channel' => 'gpon',
                    'sn' => 'ZTEGC171A71A',
                    'name' => 'Test name2',
                    'olt_id' => '53',
                    'olt_name' => 'OLT 1',
                    'board' => '1',
                    'port' => '4',
                    'onu' => '4',
                    'onu_type_id' => '2',
                    'onu_type_name' => 'ZTE-F600',
                    'zone_id' => '1',
                    'zone_name' => 'City Center',
                    'address' => null,
                    'odb_name' => 'ODB 2',
                    'odb_port' => '',
                    'seal_number' => 'L-004512',
                    'mode' => 'Routing',
                    'wan_mode' => 'PPPoE',
                    'username' => 'ppp-test2',
                    'password' => 'secret',
                    'service_ports' => [[
                        'service_port' => '100',
                        'vlan' => '150',
                        'upload_speed' => '1G',
                        'download_speed' => '1G',
                    ]],
                    'ethernet_ports' => [],
                    'wifi_ports' => [],
                    'voip_ports' => [],
                    'voip_service' => 'Enabled',
                    'voip_ip_mode' => 'DHCP',
                    'iptv' => 'Enabled',
                    'iptv_vlan' => '200',
                    'administrative_status' => 'Enabled',
                    'authorization_date' => '2021-08-30 00:00:00',
                    'is_synced_after_import' => 1,
                    'is_failed_resync_config' => 0,
                    'status' => 'Online',
                    'last_status_change' => '2025-12-30 12:00:00',
                    'signal' => '-20.5',
                    'signal_1310' => '-21.1',
                    'signal_1490' => '-22.3',
                    'latitude' => null,
                    'longitude' => null,
                    'contact' => '',
                    'applied_configuration_preset' => [
                        'preset_id' => 5,
                        'preset_name' => 'test preset',
                        'is_reversible' => true,
                        'applied_at' => '2026-07-23 06:51:54',
                        'status' => 'active',
                    ],
                ]],
            ]),
        ]);

        $controller = new OnuController;
        $request = $this->requestWithSmartOltSettings();

        $response = $controller->refresh($request);
        $controller->refresh($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('test2', $response->getData(true)['onus'][0]['id']);
        $this->assertSame('Online', $response->getData(true)['onus'][0]['status']);
        $this->assertDatabaseCount('smartolt_onus', 1);
        $this->assertDatabaseHas('smartolt_onus', [
            'organization_id' => 1,
            'unique_external_id' => 'test2',
            'sn' => 'ZTEGC171A71A',
            'name' => 'Test name2',
            'vlan' => '150',
            'status' => 'Online',
            'rx_1310' => '-21.1',
            'rx_1490' => '-22.3',
        ]);

        $storedOnu = DB::table('smartolt_onus')->first();
        $this->assertSame('secret', Crypt::decryptString($storedOnu->password));
        $this->assertSame([['service_port' => '100', 'vlan' => '150', 'upload_speed' => '1G', 'download_speed' => '1G']], json_decode($storedOnu->service_ports, true));
        $this->assertSame([
            'voip_service' => 'Enabled',
            'voip_ip_mode' => 'DHCP',
        ], json_decode($storedOnu->voip, true));
        $this->assertSame([
            'iptv' => 'Enabled',
            'iptv_vlan' => '200',
        ], json_decode($storedOnu->iptv, true));

        Http::assertSent(fn ($request) => $request->url() === 'https://isp.smartolt.com/api/onu/get_all_onus_details'
            && $request->hasHeader('X-Token', 'test-token')
        );
    }

    public function test_refresh_returns_a_specific_message_when_smartolt_rate_limits_the_request(): void
    {
        Log::spy();
        Http::fake([
            'https://isp.smartolt.com/api/onu/get_all_onus_details' => Http::response([], 429),
        ]);

        $response = (new OnuController)->refresh($this->requestWithSmartOltSettings());

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame(
            'SmartOLT rate limit reached. Wait before refreshing again.',
            $response->getData(true)['message'],
        );
        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'SmartOLT ONU details request returned an unsuccessful response.'
                && $context['organization_id'] === 1
                && $context['endpoint'] === '/api/onu/get_all_onus_details'
                && $context['status'] === 429,
        );
    }

    public function test_refresh_logs_the_shape_of_invalid_smartolt_onu_responses_without_logging_payload_values(): void
    {
        Log::spy();
        Http::fake([
            'https://isp.smartolt.com/api/onu/get_all_onus_details' => Http::response([
                'status' => true,
                'response_code' => 200,
                'onus' => [[
                    'name' => 'Private ONU name',
                    'username' => 'private-user',
                    'password' => 'private-password',
                    'status' => 'Online',
                ]],
            ]),
        ]);

        $response = (new OnuController)->refresh($this->requestWithSmartOltSettings());

        $this->assertSame(502, $response->getStatusCode());
        $loggedRedactedResponse = false;
        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use (&$loggedRedactedResponse): bool {
            $onuSample = $context['response_sample']['onus'][0] ?? [];
            $loggedRedactedResponse = $onuSample === [
                'name' => '[REDACTED]',
                'username' => '[REDACTED]',
                'password' => '[REDACTED]',
                'status' => 'Online',
            ];

            return $message === 'SmartOLT returned an invalid ONU details response.'
                && $context['organization_id'] === 1
                && $context['reason'] === 'onu_row_0_is_missing_identity'
                && $context['response_keys'] === ['status', 'response_code', 'onus']
                && ! array_key_exists('payload', $context);
        });
        $this->assertTrue($loggedRedactedResponse);
    }

    private function requestWithSmartOltSettings(): Request
    {
        $organization = new Organization;
        $organization->id = 1;
        $organization->settings = [
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
            ],
        ];

        $request = Request::create('/api/onus', 'GET');
        $request->setUserResolver(fn () => (object) ['organization' => $organization]);

        return $request;
    }
}
