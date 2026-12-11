<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_qr_accounts', function (Blueprint $table) {
            $table->id(); $table->uuid('uuid')->unique(); $table->string('label',80);
            $table->boolean('enabled')->default(false); $table->string('status',24)->default('disconnected');
            $table->text('phone')->nullable(); $table->unsignedBigInteger('event_cursor')->default(0);
            $table->unsignedBigInteger('created_by'); $table->timestamp('last_synced_at')->nullable(); $table->timestamps();
        });
        Schema::table('communication_threads', function (Blueprint $table) {
            $table->foreignId('whatsapp_qr_account_id')->nullable()->constrained('whatsapp_qr_accounts');
        });
    }

    public function down(): void
    {
        Schema::table('communication_threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('whatsapp_qr_account_id');
        });
        Schema::dropIfExists('whatsapp_qr_accounts');
    }
};
