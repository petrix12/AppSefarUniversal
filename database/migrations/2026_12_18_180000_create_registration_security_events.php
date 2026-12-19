<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('registration_security_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable()->index();
            $table->string('peer_ip', 45)->nullable();
            $table->boolean('trusted_proxy')->default(false);
            $table->string('method', 10);
            $table->string('path', 250);
            $table->string('service', 200)->nullable()->index();
            $table->string('referrer', 500)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('outcome', 40)->index();
            $table->unsignedSmallInteger('status_code');
            $table->boolean('sampled')->default(false);
            $table->timestamp('occurred_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('registration_security_events'); }
};
