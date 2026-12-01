<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('crm_quote_batch_recipients',fn (Blueprint $t)=>$t->boolean('selected')->default(true));
    }
    public function down(): void
    {
        Schema::table('crm_quote_batch_recipients',fn (Blueprint $t)=>$t->dropColumn('selected'));
    }
};
