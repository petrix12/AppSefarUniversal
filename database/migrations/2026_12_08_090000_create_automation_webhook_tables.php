<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_webhook_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('source_key', 64)->unique();
            $table->text('secret');
            $table->unsignedBigInteger('client_id');
            $table->json('allowed_events');
            $table->json('allowed_data_fields')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->timestamp('enabled_at')->nullable();
            $table->timestamps();
            $table->index(['is_enabled', 'client_id']);
        });

        Schema::create('automation_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('automation_webhook_sources')->cascadeOnDelete();
            $table->string('event_id', 100);
            $table->string('event_name', 100);
            $table->unsignedBigInteger('client_id_snapshot');
            $table->string('config_hash', 64);
            $table->string('payload_hash', 64);
            $table->string('status', 20)->default('accepted');
            $table->string('failure_code', 100)->nullable();
            $table->text('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['source_id', 'event_id'], 'automation_webhook_source_event_unique');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_webhook_deliveries');
        Schema::dropIfExists('automation_webhook_sources');
    }
};
