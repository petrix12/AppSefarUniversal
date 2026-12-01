<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_quote_batches', function (Blueprint $table) {
            $table->id(); $table->uuid('uuid')->unique(); $table->string('name');
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('servicio_id')->nullable()->constrained('servicios')->nullOnDelete();
            $table->json('prototype'); $table->string('status',30)->default('draft')->index();
            $table->timestamp('confirmed_at')->nullable(); $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable(); $table->timestamps();
        });
        Schema::create('crm_quote_batch_recipients', function (Blueprint $table) {
            $table->id(); $table->foreignId('batch_id')->constrained('crm_quote_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number'); $table->string('name')->nullable(); $table->string('email',254)->nullable();
            $table->string('status',30)->index(); $table->string('reason',120)->nullable();
            $table->foreignId('crm_quote_id')->nullable()->unique()->constrained('crm_quotes')->nullOnDelete();
            $table->timestamp('sent_at')->nullable(); $table->timestamps();
            $table->index(['batch_id','status']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('crm_quote_batch_recipients'); Schema::dropIfExists('crm_quote_batches');
    }
};
