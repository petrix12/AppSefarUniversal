<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cos_status_email_templates', function (Blueprint $table) {
            $table->id();
            $table->string('scope_key', 100)->unique();
            $table->unsignedBigInteger('cos_id')->nullable()->index();
            $table->unsignedBigInteger('fase_id')->nullable()->index();
            $table->unsignedBigInteger('paso_id')->nullable()->index();
            $table->unsignedBigInteger('subfase_id')->nullable()->index();
            $table->string('subject', 255);
            $table->mediumText('body_html');
            $table->longText('body_text')->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('cos_status_email_templates'); }
};
