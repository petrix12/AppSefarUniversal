<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        // Keep an index for the existing foreign key before removing the one-order constraint.
        Schema::table('crm_quote_payment_orders',fn (Blueprint $t)=>$t->index('crm_quote_id','crm_quote_orders_quote_lookup'));
        Schema::table('crm_quote_payment_orders',function (Blueprint $t) {
            $t->dropUnique(['crm_quote_id']);
            $t->unsignedInteger('sequence')->default(1);
            $t->unsignedBigInteger('active_quote_id')->nullable()->unique();
            $t->uuid('checkout_key')->nullable()->unique();
            $t->json('payment_summary')->nullable();
            $t->unique(['crm_quote_id','sequence'],'crm_quote_orders_sequence_unique');
        });
        DB::table('crm_quote_payment_orders')->whereIn('status',['pending','creating','uncertain'])->update(['active_quote_id'=>DB::raw('crm_quote_id')]);
        Schema::create('crm_quote_payment_requests',function (Blueprint $t) {
            $t->uuid('request_key')->primary();
            $t->foreignId('order_id')->constrained('crm_quote_payment_orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $multiple=DB::table('crm_quote_payment_orders')->select('crm_quote_id')->groupBy('crm_quote_id')->havingRaw('COUNT(*) > 1')->exists();
        $installments=DB::table('crm_quote_payment_orders as o')->join('crm_quotes as q','q.id','=','o.crm_quote_id')
            ->where(fn ($query)=>$query->whereColumn('o.amount','<>','q.total')->orWhereIn('o.status',['canceled','canceling']))->exists();
        if ($multiple || $installments) {
            throw new \RuntimeException('No se puede revertir esta migración: hay abonos o intentos cancelados. Conserve su historial.');
        }
        Schema::dropIfExists('crm_quote_payment_requests');
        Schema::table('crm_quote_payment_orders',function (Blueprint $t) {
            $t->unique('crm_quote_id');
            $t->dropUnique('crm_quote_orders_sequence_unique');
            $t->dropUnique(['active_quote_id']); $t->dropUnique(['checkout_key']);
            $t->dropIndex('crm_quote_orders_quote_lookup');
            $t->dropColumn(['sequence','active_quote_id','checkout_key','payment_summary']);
        });
    }
};
