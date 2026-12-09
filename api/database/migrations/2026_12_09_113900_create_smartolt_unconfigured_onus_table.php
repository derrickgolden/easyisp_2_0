<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smartolt_unconfigured_onus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('webhook_event_id')->constrained('smartolt_webhook_events')->cascadeOnDelete();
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

            $table->unique(
                ['webhook_event_id', 'serial_number'],
                'smartolt_unconfigured_event_serial_unique',
            );
            $table->index(['organization_id', 'olt_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smartolt_unconfigured_onus');
    }
};
