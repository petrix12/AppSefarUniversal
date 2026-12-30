<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('quick_payments') && ! Schema::hasColumn('quick_payments', 'payment_method')) {
            Schema::table('quick_payments', function (Blueprint $table): void {
                $table->string('payment_method', 20)->default('stripe')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('quick_payments') && Schema::hasColumn('quick_payments', 'payment_method')) {
            if (Schema::hasIndex('quick_payments', 'quick_payments_payment_method_index')) {
                Schema::table('quick_payments', function (Blueprint $table): void {
                    $table->dropIndex('quick_payments_payment_method_index');
                });
            }
            Schema::table('quick_payments', function (Blueprint $table): void {
                $table->dropColumn('payment_method');
            });
        }
    }
};
