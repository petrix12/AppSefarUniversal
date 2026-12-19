<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pending_registrations', function (Blueprint $table) {
            $table->id();
            $table->text('email');
            $table->char('email_hash', 64)->index();
            $table->char('token_hash', 64)->unique();
            $table->char('session_hash', 64)->index();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('pending_registrations'); }
};
