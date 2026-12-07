<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_positions', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('title');
            $table->string('employee_name');
            $table->string('department');
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('hubspot_employee_id', 64)->nullable()->unique();
            $table->string('monday_employee_id', 64)->nullable()->unique();
            $table->string('teamleader_employee_id', 64)->nullable()->unique();
            $table->foreignId('reports_to_id')->nullable()->constrained('organization_positions')->nullOnDelete();
            $table->foreignId('secondary_reports_to_id')->nullable()->constrained('organization_positions')->nullOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $roster = require database_path('data/organization.php');
        DB::transaction(function () use ($roster): void {
            $ids = [];
            foreach ($roster as $index => $row) {
                $ids[$row[0]] = DB::table('organization_positions')->insertGetId([
                    'key' => $row[0], 'title' => $row[1], 'employee_name' => $row[2],
                    'department' => $row[3], 'sort_order' => $index,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ($roster as $row) {
                DB::table('organization_positions')->where('id', $ids[$row[0]])->update([
                    'reports_to_id' => isset($row[4]) ? $ids[$row[4]] : null,
                    'secondary_reports_to_id' => isset($row[5]) ? $ids[$row[5]] : null,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_positions');
    }
};
