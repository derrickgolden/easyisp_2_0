<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\CustomerController;
use App\Services\CustomerRadiusService;
use App\Services\SubscriptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BulkExpiryDateControllerTest extends TestCase
{
    private function createCustomersTable(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->dateTime('expiry_date')->nullable();
            $table->dateTime('extension_date')->nullable();
            $table->dateTime('expiry_warning_sent_at')->nullable();
            $table->dateTime('expiry_one_hour_warning_sent_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    public function test_bulk_expiry_requires_its_dedicated_permission(): void
    {
        $request = Request::create('/api/customers/bulk-expiry', 'POST');
        $request->setUserResolver(fn () => new class {
            public int $organization_id = 7;

            public function can(string $permission): bool
            {
                return false;
            }
        });

        $response = $this->makeController()->bulkUpdateExpiry($request);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_bulk_expiry_rejects_duplicate_customers_and_non_positive_hours(): void
    {
        $request = Request::create('/api/customers/bulk-expiry', 'POST', [
            'customer_ids' => [12, 12],
            'hours' => 0,
        ]);
        $request->setUserResolver(fn () => new class {
            public int $organization_id = 7;

            public function can(string $permission): bool
            {
                return true;
            }
        });

        $response = $this->makeController()->bulkUpdateExpiry($request);
        $payload = $response->getData(true);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('customer_ids.1', $payload['errors']);
        $this->assertArrayHasKey('hours', $payload['errors']);
    }

    public function test_bulk_expiry_only_updates_expiry_dates_for_customers_in_the_users_organization(): void
    {
        $this->createCustomersTable();

        DB::table('customers')->insert([
            [
                'id' => 1,
                'organization_id' => 7,
                'expiry_date' => '2026-12-05 12:00:00',
                'extension_date' => '2026-12-10 12:00:00',
                'expiry_warning_sent_at' => '2026-12-04 12:00:00',
                'expiry_one_hour_warning_sent_at' => '2026-12-04 11:00:00',
                'status' => 'suspended',
            ],
            [
                'id' => 2,
                'organization_id' => 7,
                'expiry_date' => null,
                'extension_date' => null,
                'expiry_warning_sent_at' => null,
                'expiry_one_hour_warning_sent_at' => null,
                'status' => 'expired',
            ],
            [
                'id' => 3,
                'organization_id' => 8,
                'expiry_date' => '2026-12-05 12:00:00',
                'extension_date' => null,
                'expiry_warning_sent_at' => null,
                'expiry_one_hour_warning_sent_at' => null,
                'status' => 'active',
            ],
        ]);

        $request = Request::create('/api/customers/bulk-expiry', 'POST', [
            'customer_ids' => ['1', '2', '3'],
            'hours' => 24,
        ]);
        $request->setUserResolver(fn () => new class {
            public int $organization_id = 7;

            public function can(string $permission): bool
            {
                return true;
            }
        });

        $response = $this->makeController()->bulkUpdateExpiry($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'message' => 'Customer expiry dates updated successfully',
            'updated_count' => 1,
            'skipped_count' => 2,
        ], $response->getData(true));
        $this->assertDatabaseHas('customers', [
            'id' => 1,
            'expiry_date' => '2026-12-06 12:00:00',
            'extension_date' => '2026-12-10 12:00:00',
            'expiry_warning_sent_at' => null,
            'expiry_one_hour_warning_sent_at' => null,
            'status' => 'suspended',
        ]);
        $this->assertDatabaseHas('customers', [
            'id' => 3,
            'expiry_date' => '2026-12-05 12:00:00',
        ]);
    }

    private function makeController(): CustomerController
    {
        return new CustomerController(
            $this->createMock(CustomerRadiusService::class),
            $this->createMock(SubscriptionService::class),
        );
    }
}
