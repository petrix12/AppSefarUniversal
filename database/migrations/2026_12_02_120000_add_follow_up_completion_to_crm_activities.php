<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_activities') && ! Schema::hasColumn('crm_activities', 'follow_up_completed_at')) {
            Schema::table('crm_activities', function (Blueprint $table): void {
                $table->timestamp('follow_up_completed_at')->nullable()->after('follow_up_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_activities') && Schema::hasColumn('crm_activities', 'follow_up_completed_at')) {
            Schema::table('crm_activities', function (Blueprint $table): void {
                $table->dropColumn('follow_up_completed_at');
            });
        }
    }
};
