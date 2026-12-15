<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_quote_balance_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crm_quote_id')->unique()->constrained('crm_quotes')->cascadeOnDelete();
            $table->string('status', 20)->default('scheduled')->index();
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedInteger('generation')->default(0);
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('stop_reason', 40)->nullable();
            $table->timestamps();
        });

        // Existing balances start from their most recent recorded payment, including overdue ones.
        DB::table('crm_quotes')->where('status', 'partially_paid')->whereNull('deleted_at')->orderBy('id')
            ->chunkById(200, function ($quotes) {
                foreach ($quotes as $quote) {
                    $lastPaid = DB::table('crm_quote_payment_orders')->where('crm_quote_id', $quote->id)
                        ->where('status', 'paid')->max('paid_at');
                    if (!$lastPaid) continue;
                    DB::table('crm_quote_balance_followups')->insert([
                        'crm_quote_id' => $quote->id, 'status' => 'scheduled',
                        'due_at' => Carbon::parse($lastPaid)->addDays(30), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (DB::table('crm_quote_balance_followups')->exists()) {
            throw new RuntimeException('No se pueden eliminar los seguimientos de saldo programados o registrados.');
        }
        Schema::dropIfExists('crm_quote_balance_followups');
    }
};
