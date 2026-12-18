<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_capture_owner_notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('capture_event_id')->unique();
            $table->unsignedBigInteger('owner_id')->index();
            $table->uuid('notification_id')->unique();
            $table->timestamp('app_notified_at')->nullable();
            $table->string('email_status', 20)->default('pending')->index();
            $table->timestamp('email_started_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->unsignedBigInteger('app_mail_log_id')->nullable()->index();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('crm_capture_owner_notifications'); }
};
