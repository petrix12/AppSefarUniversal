<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('quick_payments', function (Blueprint $table): void {
            $table->text('payment_details')->nullable();
            $table->string('reconciliation_status', 30)->nullable()->index();
            $table->timestamp('reconciliation_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quick_payments', function (Blueprint $table): void {
            $table->dropIndex(['reconciliation_status']);
            $table->dropColumn(['payment_details', 'reconciliation_status', 'reconciliation_checked_at']);
        });
    }
};
