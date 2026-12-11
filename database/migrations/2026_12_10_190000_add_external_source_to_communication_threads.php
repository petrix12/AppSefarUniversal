<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('communication_threads','external_source')) {
            Schema::table('communication_threads',fn (Blueprint $table)=>$table->string('external_source',40)->nullable()->after('channel'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('communication_threads','external_source')) {
            Schema::table('communication_threads',fn (Blueprint $table)=>$table->dropColumn('external_source'));
        }
    }
};
