<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('crm_quote_email_opt_outs', function (Blueprint $table) {
            $table->id(); $table->string('email', 254)->unique(); $table->timestamp('opted_out_at'); $table->timestamps();
        });
        // Preserve explicit opt-outs already recorded in conversations or quote profiles.
        if (Schema::hasTable('communication_messages') && Schema::hasTable('communication_threads')) {
            DB::table('communication_messages as m')->join('communication_threads as t', 't.id', '=', 'm.thread_id')
                ->where('m.direction','in')->where('m.classification','unsubscribe')->where('m.status','!=','deleted')
                ->select('m.id','m.sender_email','t.contact_email')->orderBy('m.id')->chunkById(200, function ($rows) {
                    foreach ($rows as $row) $this->remember($row->sender_email ?: $row->contact_email);
                }, 'm.id', 'id');
        }
        if (Schema::hasTable('crm_quote_profiles') && Schema::hasTable('crm_quote_deliveries')) {
            DB::table('crm_quote_profiles as p')->join('crm_quote_deliveries as d','d.crm_quote_id','=','p.crm_quote_id')
                ->where('p.response_kind','unsubscribed')->where('d.status','sent')->select('d.id','d.recipient_email')
                ->orderBy('d.id')->chunkById(200, function ($rows) { foreach ($rows as $row) $this->remember($row->recipient_email); }, 'd.id', 'id');
        }
    }

    private function remember(?string $address): void
    {
        $email=mb_strtolower(trim((string)$address));
        if (filter_var($email,FILTER_VALIDATE_EMAIL)) DB::table('crm_quote_email_opt_outs')->insertOrIgnore([
            'email'=>$email,'opted_out_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function down(): void
    {
        if (DB::table('crm_quote_email_opt_outs')->exists()) throw new RuntimeException('No se pueden eliminar solicitudes de baja registradas.');
        Schema::dropIfExists('crm_quote_email_opt_outs');
    }
};
