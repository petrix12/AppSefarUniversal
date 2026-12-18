<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('communication_messages', function (Blueprint $table) {
            $table->timestamp('read_at')->nullable();
            $table->unsignedBigInteger('read_by')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->unsignedBigInteger('responded_by')->nullable();
            $table->unsignedBigInteger('response_message_id')->nullable()->index();
            $table->boolean('attention_required')->default(false);
            $table->index(['direction', 'read_at', 'handled_at'], 'communication_inbox_state');
        });
        DB::table('communication_messages')->where('direction', 'in')->whereNotNull('handled_at')
            ->update(['read_at'=>DB::raw('handled_at'), 'read_by'=>DB::raw('handled_by')]);
        DB::table('communication_messages')->where('direction', 'in')->whereNull('handled_at')
            ->whereIn('classification', ['negative','unsubscribe','unknown','help'])->update(['attention_required'=>true]);
        DB::table('communication_messages')->where('direction','out')->whereIn('kind',['manual','ai_reply'])
            ->whereIn('status',['sent','delivered','read'])->whereNotNull('reply_to_message_id')->orderBy('id')->chunkById(200,function ($responses) {
                foreach ($responses as $response) DB::table('communication_messages')->where('id',$response->reply_to_message_id)
                    ->where('thread_id',$response->thread_id)->where('direction','in')->update([
                        'responded_at'=>$response->sent_at ?: $response->created_at,'responded_by'=>$response->created_by,'response_message_id'=>$response->id,
                    ]);
            });
        Schema::create('communication_automation_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('message_id')->unique();
            $table->string('status', 24)->default('pending')->index();
            $table->timestamp('leased_until')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('communication_automation_tasks');
        Schema::table('communication_messages', function (Blueprint $table) {
            $table->dropIndex('communication_inbox_state');
            $table->dropIndex(['response_message_id']);
            $table->dropColumn(['read_at','read_by','responded_at','responded_by','response_message_id','attention_required']);
        });
    }
};
