<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('communication_mail_accounts', function (Blueprint $table): void {
            $table->string('smtp_host')->nullable()->change();
            $table->string('username')->nullable()->change();
            $table->text('password')->nullable()->change();
            $table->text('google_refresh_token')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('communication_mail_accounts', function (Blueprint $table): void {
            // Keep these credential fields nullable: connected Google-only rows do not have SMTP data.
            $table->dropColumn('google_refresh_token');
        });
    }
};
