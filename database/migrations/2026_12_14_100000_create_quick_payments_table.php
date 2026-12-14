<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('quick_payments', function(Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique(); $t->char('token_hash',64)->unique();
            $t->text('payer_name'); $t->text('payer_email'); $t->unsignedBigInteger('amount_minor'); $t->char('currency',3)->default('EUR');
            $t->string('status',30)->default('pending')->index(); $t->string('stripe_mode',10);
            $t->string('checkout_session_id')->nullable()->unique(); $t->text('checkout_url')->nullable(); $t->string('payment_intent_id')->nullable()->unique();
            $t->timestamp('last_checked_at')->nullable()->index(); $t->timestamp('checkout_started_at')->nullable(); $t->timestamp('paid_at')->nullable();
            $t->timestamp('notification_sent_at')->nullable(); $t->timestamp('notification_leased_until')->nullable(); $t->boolean('notification_failed')->default(false);
            $t->unsignedBigInteger('matched_client_id')->nullable()->index(); $t->unsignedBigInteger('matched_by')->nullable(); $t->timestamp('matched_at')->nullable(); $t->text('match_note')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('quick_payments'); }
};
