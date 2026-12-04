<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cos_status_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('revision')->default(0);
            $table->char('fingerprint', 64);
            $table->json('statuses');
            $table->string('source', 32)->nullable();
            $table->timestamp('calculated_at');
            $table->timestamps();
        });

        Schema::create('cos_status_notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('cos_id');
            $table->unsignedBigInteger('revision');
            $table->json('previous_status')->nullable();
            $table->json('current_status');
            $table->char('status_fingerprint', 64);
            $table->string('source', 32);
            $table->string('status', 24)->default('pending')->index();
            $table->string('recipient')->nullable();
            $table->string('subject')->nullable();
            $table->unsignedBigInteger('template_id')->nullable();
            $table->unsignedBigInteger('app_mail_log_id')->nullable()->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error_code', 100)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'cos_id', 'revision'], 'cos_status_notification_transition_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cos_status_notifications');
        Schema::dropIfExists('cos_status_states');
    }
};
