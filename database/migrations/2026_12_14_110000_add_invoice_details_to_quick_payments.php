<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::table('quick_payments',function(Blueprint $t):void {
            $t->text('payment_concept')->nullable();
            $t->unsignedBigInteger('factura_id')->nullable()->unique();
        });
    }
    public function down(): void
    {
        Schema::table('quick_payments',function(Blueprint $t):void {
            $t->dropUnique(['factura_id']);
            $t->dropColumn(['payment_concept','factura_id']);
        });
    }
};
