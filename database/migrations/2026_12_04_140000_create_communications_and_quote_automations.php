<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('communication_mail_accounts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->unique(); $t->string('email'); $t->string('display_name');
            $t->string('smtp_host'); $t->unsignedSmallInteger('smtp_port')->default(587); $t->string('encryption', 10)->default('tls');
            $t->string('username'); $t->text('password'); $t->boolean('enabled')->default(true);
            $t->string('tested_fingerprint', 64)->nullable(); $t->timestamp('tested_at')->nullable(); $t->timestamps();
        });
        Schema::create('communication_threads', function (Blueprint $t) {
            $t->id(); $t->string('identity', 64)->unique(); $t->string('channel', 24); $t->string('contact_name')->nullable(); $t->string('contact_email')->nullable();
            $t->unsignedBigInteger('client_id')->nullable()->index(); $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->string('workspace_id', 64)->nullable(); $t->string('conversation_id', 64)->nullable();
            $t->string('contact_id', 64)->nullable(); $t->string('connection_id', 64)->nullable();
            $t->timestamp('last_message_at')->nullable()->index(); $t->timestamps();
        });
        Schema::create('communication_messages', function (Blueprint $t) {
            $t->id(); $t->foreignId('thread_id')->constrained('communication_threads'); $t->string('source_key', 64)->unique();
            $t->string('direction', 3); $t->string('kind', 32)->default('manual'); $t->string('status', 24)->default('pending')->index();
            $t->string('subject')->nullable(); $t->longText('body'); $t->text('recipients'); $t->string('sender_email')->nullable();
            $t->longText('headers')->nullable(); $t->string('provider_message_id')->nullable()->index();
            $t->unsignedBigInteger('quote_id')->nullable()->index(); $t->unsignedBigInteger('quote_delivery_id')->nullable();
            $t->unsignedBigInteger('sender_account_id')->nullable(); $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('reply_to_message_id')->nullable(); $t->unsignedBigInteger('brightbean_outbound_id')->nullable()->index();
            $t->unsignedBigInteger('app_mail_log_id')->nullable()->index();
            $t->string('classification', 24)->nullable()->index(); $t->unsignedTinyInteger('confidence')->nullable();
            $t->timestamp('handled_at')->nullable(); $t->unsignedBigInteger('handled_by')->nullable();
            $t->timestamp('received_at')->nullable(); $t->timestamp('sent_at')->nullable();
            $t->uuid('lease')->nullable(); $t->timestamp('leased_until')->nullable(); $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('error_code', 64)->nullable(); $t->timestamps(); $t->index(['thread_id', 'created_at']);
        });
        Schema::create('crm_quote_automation_tasks', function (Blueprint $t) {
            $t->id(); $t->string('identity', 64)->unique(); $t->unsignedBigInteger('quote_id')->index();
            $t->unsignedBigInteger('delivery_id')->nullable(); $t->unsignedBigInteger('message_id')->nullable();
            $t->string('kind', 24); $t->string('status', 24)->default('pending')->index();
            $t->uuid('lease')->nullable(); $t->timestamp('leased_until')->nullable(); $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('error_code', 64)->nullable(); $t->timestamps();
        });
        Schema::table('crm_quote_deliveries', function (Blueprint $t) {
            $t->string('trigger', 24)->default('scheduled'); $t->text('message_body')->nullable();
            $t->unsignedBigInteger('sender_account_id')->nullable();
        });
        // Import recorded answers without notifying or replying to old messages.
        \App\Models\CrmQuoteProfile::whereNotNull('responded_at')->with('quote.client','quote.lead','quote.latestSentDelivery')->chunkById(100,function ($profiles) {
            foreach ($profiles as $profile) {
                $quote=$profile->quote; $sent=$quote?->latestSentDelivery;
                if (!$quote || !$sent || empty($sent->snapshot['recipient'])) continue;
                $service=app(\App\Services\CommunicationService::class); $service->quoteSent($sent);
                $thread=$service->emailThread($quote->client,$quote->lead,$sent->recipient_email,$sent->snapshot['recipient']);
                \App\Models\CommunicationMessage::firstOrCreate(['source_key'=>hash('sha256','legacy-quote-response:'.$profile->id.':'.$profile->responded_at->toIso8601String())],[
                    'thread_id'=>$thread->id,'direction'=>'in','kind'=>'quote_response','status'=>'received','quote_id'=>$quote->id,
                    'quote_delivery_id'=>$sent->id,'sender_email'=>$sent->recipient_email,'subject'=>'Respuesta a '.$quote->quote_number,
                    'body'=>$profile->response_message ?: match($profile->response_kind){'rejected'=>'El representado rechazó el presupuesto.','unsubscribed'=>'Solicitó no recibir más recordatorios.','interested'=>'Expresó interés en el presupuesto.','question'=>'Solicitó ayuda con el presupuesto.',default=>'Respuesta registrada por el equipo.'},
                    'recipients'=>[config('communications.reply_to','app@sefaruniversal.eu')],'received_at'=>$profile->responded_at,
                    'classification'=>match($profile->response_kind){'rejected'=>'negative','unsubscribed'=>'unsubscribe','interested','accepted'=>'positive','question'=>'help',default=>'unknown'},
                    'headers'=>['imported_history'=>true],
                ]);
                $thread->update(['last_message_at'=>$profile->responded_at]);
            }
        });
    }
    public function down(): void
    {
        Schema::table('crm_quote_deliveries', fn (Blueprint $t) => $t->dropColumn(['trigger', 'message_body', 'sender_account_id']));
        Schema::dropIfExists('crm_quote_automation_tasks'); Schema::dropIfExists('communication_messages');
        Schema::dropIfExists('communication_threads'); Schema::dropIfExists('communication_mail_accounts');
    }
};
