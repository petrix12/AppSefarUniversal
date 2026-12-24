<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('quick_payment_allocations')) return;

        Schema::create('quick_payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quick_payment_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('position');
            $table->text('beneficiary_details');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('matched_client_id')->nullable()->index();
            $table->unsignedBigInteger('factura_id')->nullable()->unique();
            $table->unsignedBigInteger('matched_by')->nullable();
            $table->timestamp('matched_at')->nullable();
            $table->text('match_note')->nullable();
            $table->string('reconciliation_status', 30)->default('pending');
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['quick_payment_id', 'position']);
            $table->unique(['quick_payment_id', 'matched_client_id'], 'quick_allocations_parent_client_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_payment_allocations');
    }
};
