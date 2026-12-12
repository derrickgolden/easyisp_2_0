<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smartolt_onus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('olt_id', 100)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('unique_external_id', 100)->nullable();
            $table->string('pon_type', 32)->nullable();
            $table->string('gpon_channel', 32)->nullable();
            $table->string('sn', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('olt_name')->nullable();
            $table->string('onu_type_id', 100)->nullable();
            $table->string('onu_type_name')->nullable();
            $table->string('board', 32)->nullable();
            $table->string('port', 32)->nullable();
            $table->string('onu_number', 32)->nullable();
            $table->string('zone_id', 100)->nullable();
            $table->string('zone_name')->nullable();
            $table->text('address')->nullable();
            $table->string('odb_name')->nullable();
            $table->string('odb_port', 32)->nullable();
            $table->string('seal_number', 100)->nullable();
            $table->string('vlan', 32)->nullable();
            $table->string('mode', 64)->nullable();
            $table->string('wan_mode', 100)->nullable();
            $table->string('pppoe_username')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('subnet_mask', 45)->nullable();
            $table->string('default_gateway', 45)->nullable();
            $table->string('dns1', 45)->nullable();
            $table->string('dns2', 45)->nullable();
            $table->text('password')->nullable();
            $table->string('mgmt_ip_mode', 64)->nullable();
            $table->string('mgmt_ip_address', 45)->nullable();
            $table->string('mgmt_ip_subnet_mask', 45)->nullable();
            $table->string('mgmt_ip_default_gateway', 45)->nullable();
            $table->string('mgmt_ip_dns1', 45)->nullable();
            $table->string('mgmt_ip_dns2', 45)->nullable();
            $table->string('mgmt_ip_service_port', 32)->nullable();
            $table->string('mgmt_ip_vlan', 32)->nullable();
            $table->string('mgmt_ip_cvlan', 32)->nullable();
            $table->string('mgmt_ip_svlan', 32)->nullable();
            $table->string('mgmt_ip_tag_transform_mode', 64)->nullable();
            $table->json('voip')->nullable();
            $table->json('iptv')->nullable();
            $table->string('custom_template_name')->nullable();
            $table->string('tr069', 32)->nullable();
            $table->string('tr069_profile')->nullable();
            $table->string('tr069_device_id')->nullable();
            $table->string('catv', 32)->nullable();
            $table->string('status', 32)->nullable();
            $table->string('admin_status', 32)->nullable();
            $table->dateTime('authorization_date')->nullable();
            $table->boolean('is_synced_after_import')->nullable();
            $table->boolean('is_failed_resync_config')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->decimal('rx_1310', 8, 2)->nullable();
            $table->decimal('rx_1490', 8, 2)->nullable();
            $table->string('signal_quality', 32)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('contact')->nullable();
            $table->timestamp('signal_updated_at')->nullable();
            $table->json('service_ports')->nullable();
            $table->json('ethernet_ports')->nullable();
            $table->json('wifi_ports')->nullable();
            $table->json('voip_ports')->nullable();
            $table->string('preset_id', 100)->nullable();
            $table->string('preset_name')->nullable();
            $table->boolean('preset_is_reversible')->nullable();
            $table->timestamp('preset_applied_at')->nullable();
            $table->string('preset_status', 32)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'olt_id']);
            $table->index(['organization_id', 'status']);
            $table->unique(['organization_id', 'unique_external_id'], 'smartolt_onus_org_ext_unique');
            $table->unique(['organization_id', 'sn'], 'smartolt_onus_org_sn_unique');
            $table->index(['organization_id', 'pppoe_username']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smartolt_onus');
    }
};
