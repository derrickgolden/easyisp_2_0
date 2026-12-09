<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smartolt_olts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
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

            $table->unique(['organization_id', 'smartolt_olt_id'], 'smartolt_olts_org_olt_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smartolt_olts');
    }
};
