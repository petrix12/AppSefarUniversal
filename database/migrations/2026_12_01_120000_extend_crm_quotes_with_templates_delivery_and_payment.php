<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_quote_templates', function (Blueprint $t) {
            $t->id(); $t->foreignId('servicio_id')->nullable()->unique()->constrained('servicios')->nullOnDelete();
            $t->string('name'); $t->string('slug')->unique(); $t->json('content');
            $t->unsignedInteger('revision')->default(1); $t->unsignedBigInteger('updated_by')->nullable(); $t->timestamps();
        });
        Schema::table('crm_quotes', function (Blueprint $t) {
            $t->foreignId('servicio_id')->nullable()->constrained('servicios')->nullOnDelete();
        });
        Schema::create('crm_quote_profiles', function (Blueprint $t) {
            $t->id(); $t->foreignId('crm_quote_id')->unique()->constrained('crm_quotes')->cascadeOnDelete();
            $t->foreignId('template_id')->nullable()->constrained('crm_quote_templates')->nullOnDelete();
            $t->json('content'); $t->unsignedInteger('revision')->default(1);
            $t->string('delivery_provider', 20)->default('app');
            $t->boolean('followups_enabled')->default(true); $t->unsignedTinyInteger('followup_count')->default(0);
            $t->timestamp('next_followup_at')->nullable()->index(); $t->timestamp('first_sent_at')->nullable();
            $t->timestamp('last_sent_at')->nullable(); $t->timestamp('stopped_at')->nullable(); $t->string('stop_reason', 40)->nullable();
            $t->string('response_kind', 30)->nullable(); $t->text('response_message')->nullable(); $t->timestamp('responded_at')->nullable();
            $t->timestamps();
        });
        Schema::create('crm_quote_deliveries', function (Blueprint $t) {
            $t->id(); $t->foreignId('crm_quote_id')->constrained('crm_quotes')->cascadeOnDelete();
            $t->unsignedInteger('revision'); $t->string('kind', 20); $t->unsignedTinyInteger('sequence')->default(0);
            $t->string('reservation_key')->unique(); $t->string('token_hash', 64)->unique(); $t->text('token');
            $t->json('snapshot'); $t->string('recipient_email', 254); $t->string('status', 20)->default('reserved');
            $t->unsignedBigInteger('app_mail_log_id')->nullable()->index(); $t->string('error_code', 40)->nullable();
            $t->timestamp('sent_at')->nullable(); $t->timestamp('opened_at')->nullable(); $t->timestamp('viewed_at')->nullable();
            $t->timestamp('pdf_downloaded_at')->nullable(); $t->timestamps();
            $t->index(['crm_quote_id', 'kind', 'status']);
        });
        Schema::create('crm_quote_payment_orders', function (Blueprint $t) {
            $t->id(); $t->uuid('uuid')->unique(); $t->foreignId('crm_quote_id')->unique()->constrained('crm_quotes')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users'); $t->unsignedInteger('revision'); $t->decimal('amount', 12, 2);
            $t->char('currency', 3); $t->string('status', 20)->default('pending'); $t->string('payment_intent_id')->nullable()->unique();
            $t->json('snapshot');
            $t->string('stripe_mode', 10); $t->uuid('lease')->nullable(); $t->timestamp('leased_until')->nullable();
            $t->timestamp('payment_started_at')->nullable(); $t->timestamp('paid_at')->nullable();
            $t->unsignedBigInteger('compra_id')->nullable(); $t->unsignedBigInteger('factura_id')->nullable();
            $t->string('receipt_status', 20)->default('pending'); $t->timestamp('receipt_sent_at')->nullable(); $t->timestamps();
        });
        $service = DB::table('servicios')->where('nombre', 'Recurso de Alzada')->value('id');
        DB::table('crm_quote_templates')->insert(['servicio_id' => $service,
            'name' => 'Estrategia Jurídico Administrativa España · Fase I', 'slug' => 'estrategia-juridico-administrativa-espana',
            'content' => json_encode(config('crm_quotes.strategy'), JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_quote_payment_orders'); Schema::dropIfExists('crm_quote_deliveries');
        Schema::dropIfExists('crm_quote_profiles');
        Schema::table('crm_quotes', fn (Blueprint $t) => $t->dropConstrainedForeignId('servicio_id'));
        Schema::dropIfExists('crm_quote_templates');
    }
};
