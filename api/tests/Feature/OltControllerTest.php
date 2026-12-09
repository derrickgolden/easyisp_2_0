<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OltController;
use App\Http\Controllers\Api\OrganizationController;
use App\Models\Organization;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OltControllerTest extends TestCase
{
    public function test_easytech_provider_returns_an_empty_olt_list_without_calling_an_external_api(): void
    {
        Http::fake();

        $response = (new OltController)->index($this->requestWithOrganization([
            'olt-gateway' => ['provider' => 'easytech'],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'provider' => 'easytech',
            'olts' => [],
        ], $response->getData(true));
        Http::assertNothingSent();
    }

    public function test_smartolt_provider_fetches_and_normalizes_the_olt_list(): void
    {
        $this->prepareSmartOltDatabase();

        Http::fake([
            'https://isp.smartolt.com/api/system/get_olts' => Http::response([
                'response' => [[
                    'id' => 1,
                    'name' => 'Main OLT',
                    'olt_hardware_version' => 'Huawei',
                    'ip' => '192.0.2.10',
                    'subscription_expired' => false,
                ], [
                    'id' => 2,
                    'name' => 'Backup OLT',
                    'subscription_expired' => true,
                ], [
                    'id' => 3,
                    'name' => 'C600',
                    'olt_hardware_version' => 'C600',
                    'subscription_expired' => false,
                ]],
            ]),
            'https://isp.smartolt.com/api/olt/get_olts_uptime_and_env_temperature' => Http::response([
                'status' => true,
                'response' => [[
                    'olt_id' => '3',
                    'olt_name' => 'C600',
                    'uptime' => '431 days, 02:32',
                    'env_temp' => '33°C',
                    'voltage' => null,
                    'voltage_read_at' => null,
                    'power_state' => null,
                ], [
                    'olt_id' => '2',
                    'olt_name' => 'ZTE',
                    'uptime' => '93 days, 10:48',
                    'env_temp' => '38°C',
                    'voltage' => 51.2,
                    'voltage_read_at' => '2026-11-02 10:46:03',
                    'power_state' => 'on_battery',
                ], [
                    'olt_id' => '1',
                    'olt_name' => 'Huawei',
                    'uptime' => '576 days, 21:05',
                    'env_temp' => '24°C',
                    'voltage' => 53.6,
                    'voltage_read_at' => '2026-11-02 10:45:12',
                    'power_state' => 'normal',
                ]],
            ]),
        ]);

        $response = (new OltController)->index($this->requestWithOrganization([
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
            ],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'provider' => 'smartolt',
            'olts' => [[
                'id' => '1',
                'name' => 'Main OLT',
                'model' => 'Huawei',
                'ip_address' => '192.0.2.10',
                'status' => 'active',
                'uptime' => '576 days, 21:05',
                'env_temp' => '24°C',
                'voltage' => 53.6,
                'voltage_read_at' => '2026-11-02 10:45:12',
                'power_state' => 'normal',
            ], [
                'id' => '2',
                'name' => 'Backup OLT',
                'model' => null,
                'ip_address' => null,
                'status' => 'expired',
                'uptime' => '93 days, 10:48',
                'env_temp' => '38°C',
                'voltage' => 51.2,
                'voltage_read_at' => '2026-11-02 10:46:03',
                'power_state' => 'on_battery',
            ], [
                'id' => '3',
                'name' => 'C600',
                'model' => 'C600',
                'ip_address' => null,
                'status' => 'active',
                'uptime' => '431 days, 02:32',
                'env_temp' => '33°C',
                'voltage' => null,
                'voltage_read_at' => null,
                'power_state' => null,
            ]],
        ], $response->getData(true));

        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://isp.smartolt.com/api/system/get_olts'
            && $request->hasHeader('X-Token', 'test-token')
        );
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://isp.smartolt.com/api/olt/get_olts_uptime_and_env_temperature'
            && $request->hasHeader('X-Token', 'test-token')
        );
    }

    public function test_smartolt_index_returns_cached_olts_without_refreshing_them(): void
    {
        $this->prepareSmartOltDatabase();

        DB::table('smartolt_olts')->insert([
            'organization_id' => 1,
            'smartolt_olt_id' => '1',
            'name' => 'Cached OLT',
            'olt_hardware_version' => 'Huawei-MA5683T',
            'ip_address' => '192.0.2.10',
            'subscription_expired' => false,
            'uptime' => '3 days, 04:54',
            'env_temp' => '35°C',
            'voltage' => 53.6,
            'voltage_read_at' => '2026-12-09 10:00:00',
            'power_state' => 'normal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::fake();

        $response = (new OltController)->index($this->requestWithOrganization([
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
            ],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Cached OLT', $response->getData(true)['olts'][0]['name']);
        $this->assertSame('active', $response->getData(true)['olts'][0]['status']);
        $this->assertSame(53.6, $response->getData(true)['olts'][0]['voltage']);
        Http::assertNothingSent();
    }

    public function test_smartolt_provider_registers_fetched_olt_and_telemetry_for_its_organization(): void
    {
        $this->prepareSmartOltDatabase();

        Http::fake([
            'https://isp.smartolt.com/api/system/get_olts' => Http::response([
                'response' => [[
                    'id' => '1',
                    'name' => 'Main OLT',
                    'olt_hardware_version' => 'Huawei-MA5683T',
                    'ip' => '192.0.2.10',
                    'telnet_port' => '23',
                    'snmp_port' => '161',
                    'olt_type' => 'huawei',
                    'subscription_expired' => false,
                ]],
            ]),
            'https://isp.smartolt.com/api/olt/get_olts_uptime_and_env_temperature' => Http::response([
                'status' => true,
                'response' => [[
                    'olt_id' => '1',
                    'uptime' => '3 days, 04:54',
                    'env_temp' => '35°C',
                    'voltage' => 53.6,
                    'voltage_read_at' => '2026-12-09 10:00:00',
                    'power_state' => 'normal',
                ]],
            ]),
        ]);

        $response = (new OltController)->index($this->requestWithOrganization([
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
            ],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Main OLT', $response->getData(true)['olts'][0]['name']);
        $this->assertDatabaseHas('smartolt_olts', [
            'organization_id' => 1,
            'smartolt_olt_id' => '1',
            'name' => 'Main OLT',
            'olt_hardware_version' => 'Huawei-MA5683T',
            'ip_address' => '192.0.2.10',
            'telnet_port' => 23,
            'snmp_port' => 161,
            'olt_type' => 'huawei',
            'subscription_expired' => false,
            'uptime' => '3 days, 04:54',
            'env_temp' => '35°C',
            'voltage' => 53.6,
            'voltage_read_at' => '2026-12-09 10:00:00',
            'power_state' => 'normal',
        ]);
    }

    public function test_smartolt_provider_fetches_and_normalizes_onu_statuses(): void
    {
        Http::fake([
            'https://isp.smartolt.com/api/onu/get_onus_statuses' => Http::response([
                'status' => true,
                'response' => [[
                    'unique_external_id' => 'test1',
                    'sn' => 'ZTEGC1D48C98',
                    'olt_id' => '53',
                    'board' => '0',
                    'port' => '3',
                    'onu' => '20',
                    'zone_id' => '1',
                    'name' => 'test 1',
                    'address' => '',
                    'contact' => '',
                    'odb_id' => null,
                    'status' => 'Online',
                    'last_status_change' => '2025-12-30 12:00:00',
                ], [
                    'unique_external_id' => 'test2',
                    'sn' => 'ZTEGC171A71A',
                    'olt_id' => '53',
                    'board' => '1',
                    'port' => '4',
                    'onu' => '4',
                    'zone_id' => '1',
                    'name' => 'test 2',
                    'address' => '',
                    'contact' => '',
                    'odb_id' => null,
                    'status' => 'Offline',
                    'last_status_change' => '2025-12-30 12:00:00',
                ]],
            ]),
        ]);

        $response = (new OltController)->onus($this->requestWithOrganization([
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'https://isp.smartolt.com',
                'smartolt_api_token' => 'test-token',
            ],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'provider' => 'smartolt',
            'onus' => [[
                'id' => 'test1',
                'external_id' => 'test1',
                'serial_number' => 'ZTEGC1D48C98',
                'name' => 'test 1',
                'olt_id' => '53',
                'board' => '0',
                'port' => '3',
                'onu_number' => '20',
                'zone_id' => '1',
                'address' => null,
                'contact' => null,
                'odb_id' => null,
                'status' => 'Online',
                'last_status_change' => '2025-12-30 12:00:00',
            ], [
                'id' => 'test2',
                'external_id' => 'test2',
                'serial_number' => 'ZTEGC171A71A',
                'name' => 'test 2',
                'olt_id' => '53',
                'board' => '1',
                'port' => '4',
                'onu_number' => '4',
                'zone_id' => '1',
                'address' => null,
                'contact' => null,
                'odb_id' => null,
                'status' => 'Offline',
                'last_status_change' => '2025-12-30 12:00:00',
            ]],
        ], $response->getData(true));

        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://isp.smartolt.com/api/onu/get_onus_statuses'
            && $request->hasHeader('X-Token', 'test-token')
        );
    }

    public function test_smartolt_provider_requires_a_valid_account_url_and_token(): void
    {
        Http::fake();

        $response = (new OltController)->refresh($this->requestWithOrganization([
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_url' => 'http://127.0.0.1',
                'smartolt_api_token' => 'test-token',
            ],
        ]));

        $this->assertSame(422, $response->getStatusCode());
        Http::assertNothingSent();
    }

    public function test_organization_settings_responses_do_not_include_olt_secrets(): void
    {
        $response = (new OrganizationController)->index($this->requestWithOrganization([
            'olt-gateway' => [
                'provider' => 'smartolt',
                'smartolt_api_token' => 'test-token',
                'smartolt_webhook_secret' => 'test-webhook-secret',
                'olt_password' => 'test-password',
            ],
        ]));

        $payload = $response->getData(true);
        $this->assertTrue($payload['settings']['olt-gateway']['smartolt_api_token_configured']);
        $this->assertTrue($payload['settings']['olt-gateway']['smartolt_webhook_secret_configured']);
        $this->assertTrue($payload['settings']['olt-gateway']['olt_password_configured']);
        $this->assertArrayNotHasKey('smartolt_api_token', $payload['settings']['olt-gateway']);
        $this->assertArrayNotHasKey('smartolt_webhook_secret', $payload['settings']['olt-gateway']);
        $this->assertArrayNotHasKey('olt_password', $payload['settings']['olt-gateway']);
    }

    private function requestWithOrganization(array $settings): Request
    {
        $organization = new Organization;
        $organization->id = 1;
        $organization->settings = $settings;

        $request = Request::create('/api/olts', 'GET');
        $request->setUserResolver(fn () => (object) ['organization' => $organization]);

        return $request;
    }

    private function prepareSmartOltDatabase(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for OLT persistence tests.');
        }

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');

        Schema::create('smartolt_olts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('smartolt_olt_id', 100);
            $table->string('name');
            $table->string('olt_hardware_version')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->unsignedSmallInteger('telnet_port')->nullable();
            $table->unsignedSmallInteger('snmp_port')->nullable();
            $table->string('olt_type')->nullable();
            $table->boolean('subscription_expired')->nullable();
            $table->string('uptime')->nullable();
            $table->string('env_temp')->nullable();
            $table->decimal('voltage', 8, 2)->nullable();
            $table->string('voltage_read_at')->nullable();
            $table->string('power_state')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'smartolt_olt_id']);
        });
    }
}
