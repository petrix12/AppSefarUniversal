<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('crm_quote_payment_orders', function (Blueprint $table) {
            $table->string('external_method', 30)->nullable();
            $table->string('external_reference', 160)->nullable();
            $table->string('external_identity', 64)->nullable()->unique();
            $table->unsignedBigInteger('recorded_by_user_id')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('crm_quote_payment_orders')->whereNotNull('external_identity')->exists()) {
            throw new RuntimeException('No se puede revertir: existen abonos externos registrados que deben conservarse.');
        }
        Schema::table('crm_quote_payment_orders', function (Blueprint $table) {
            $table->dropUnique(['external_identity']);
            $table->dropColumn(['external_method', 'external_reference', 'external_identity', 'recorded_by_user_id']);
        });
    }
};
