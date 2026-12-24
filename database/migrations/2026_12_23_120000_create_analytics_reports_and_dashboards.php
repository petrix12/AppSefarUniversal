<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('analytics_reports')) {
            Schema::create('analytics_reports', function (Blueprint $table) {
                $table->id(); $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('name', 140); $table->json('definition'); $table->timestamps();
            });
        }
        if (! Schema::hasTable('analytics_dashboards')) {
            Schema::create('analytics_dashboards', function (Blueprint $table) {
                $table->id(); $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('name', 140); $table->timestamps();
            });
        }
        if (! Schema::hasTable('analytics_widgets')) {
            Schema::create('analytics_widgets', function (Blueprint $table) {
                $table->id(); $table->foreignId('analytics_dashboard_id')->constrained()->cascadeOnDelete();
                $table->foreignId('analytics_report_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('sort_order')->default(0); $table->timestamps();
                $table->unique(['analytics_dashboard_id', 'analytics_report_id']);
            });
        }

        foreach ([
            'analytics_reports' => ['id', 'created_by_user_id', 'name', 'definition', 'created_at', 'updated_at'],
            'analytics_dashboards' => ['id', 'created_by_user_id', 'name', 'created_at', 'updated_at'],
            'analytics_widgets' => ['id', 'analytics_dashboard_id', 'analytics_report_id', 'sort_order', 'created_at', 'updated_at'],
        ] as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                throw new \RuntimeException("La tabla {$table} existe con una estructura incompatible. Revisa sus columnas antes de continuar; no se han reemplazado sus datos.");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_widgets'); Schema::dropIfExists('analytics_dashboards'); Schema::dropIfExists('analytics_reports');
    }
};
