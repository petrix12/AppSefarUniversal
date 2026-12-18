<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_followups', function (Blueprint $table) {
            $table->id();$table->string('source_type', 16);$table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('client_id')->nullable()->index();$table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->unsignedBigInteger('owner_id')->nullable();$table->unsignedBigInteger('task_id')->nullable();
            $table->longText('context');$table->timestamp('prepared_at')->nullable()->index();$table->string('error_code', 80)->nullable();
            $table->timestamps();$table->unique(['source_type','source_id']);
        });
        Schema::create('crm_followup_recipients', function (Blueprint $table) {
            $table->id();$table->unsignedBigInteger('followup_id')->index();$table->string('email_hash', 64);$table->text('email');
            $table->unsignedBigInteger('user_id')->nullable()->index();$table->boolean('is_owner')->default(false);$table->boolean('is_interested')->default(false);
            $table->boolean('send_email')->default(true);$table->uuid('notification_id')->nullable()->index();$table->timestamp('app_notified_at')->nullable();
            $table->string('email_status', 20)->default('pending')->index();$table->timestamp('email_started_at')->nullable();$table->timestamp('email_sent_at')->nullable();
            $table->unsignedBigInteger('app_mail_log_id')->nullable();$table->string('error_code', 80)->nullable();$table->timestamps();
            $table->unique(['followup_id','email_hash']);
        });
    }

    public function down(): void { Schema::dropIfExists('crm_followup_recipients');Schema::dropIfExists('crm_followups'); }
};
