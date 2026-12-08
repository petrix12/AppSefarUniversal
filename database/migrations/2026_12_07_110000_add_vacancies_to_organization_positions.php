<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_positions', function (Blueprint $table): void {
            $table->boolean('is_vacant')->default(false);
        });

        // Preserve the position and the former employee's account/history.
        DB::table('organization_positions')->where('key', 'community-gabriela')
            ->whereIn('employee_name', ['', 'Gabriela Romero', 'Vacante'])->update([
                'employee_name' => '', 'is_vacant' => true, 'user_id' => null,
                'hubspot_employee_id' => null, 'monday_employee_id' => null, 'teamleader_employee_id' => null,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        Schema::table('organization_positions', fn (Blueprint $table) => $table->dropColumn('is_vacant'));
    }
};
