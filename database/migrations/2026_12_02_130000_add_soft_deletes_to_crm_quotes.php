<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_quotes')) {
            return;
        }

        Schema::table('crm_quotes', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_quotes', 'deleted_at')) {
                $table->softDeletes();
            }
            if (! Schema::hasColumn('crm_quotes', 'deleted_by')) {
                $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('crm_quotes')) {
            return;
        }

        Schema::table('crm_quotes', function (Blueprint $table): void {
            if (Schema::hasColumn('crm_quotes', 'deleted_by')) {
                $table->dropConstrainedForeignId('deleted_by');
            }
            if (Schema::hasColumn('crm_quotes', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
