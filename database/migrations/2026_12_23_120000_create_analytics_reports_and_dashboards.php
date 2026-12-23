<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('analytics_reports', function (Blueprint $table) {
            $table->id(); $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 140); $table->json('definition'); $table->timestamps();
        });
        Schema::create('analytics_dashboards', function (Blueprint $table) {
            $table->id(); $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 140); $table->timestamps();
        });
        Schema::create('analytics_widgets', function (Blueprint $table) {
            $table->id(); $table->foreignId('analytics_dashboard_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analytics_report_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0); $table->timestamps();
            $table->unique(['analytics_dashboard_id', 'analytics_report_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_widgets'); Schema::dropIfExists('analytics_dashboards'); Schema::dropIfExists('analytics_reports');
    }
};
