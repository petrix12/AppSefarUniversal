<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('quick_payments') && ! Schema::hasColumn('quick_payments', 'checkout_ui')) {
            Schema::table('quick_payments', function (Blueprint $table): void {
                $table->string('checkout_ui', 20)->default('hosted_page');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('quick_payments') && Schema::hasColumn('quick_payments', 'checkout_ui')) {
            Schema::table('quick_payments', function (Blueprint $table): void {
                $table->dropColumn('checkout_ui');
            });
        }
    }
};
