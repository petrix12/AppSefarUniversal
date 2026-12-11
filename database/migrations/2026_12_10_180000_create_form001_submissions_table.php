<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('form001_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('form_id', 64);
            $table->char('schema_hash', 64);
            $table->uuid('idempotency_key');
            $table->longText('responses');
            $table->longText('schema_snapshot');
            $table->char('payload_hash', 64);
            $table->longText('files')->nullable();
            $table->string('status', 40)->default('received_pending_validation');
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'form_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form001_submissions');
    }
};
