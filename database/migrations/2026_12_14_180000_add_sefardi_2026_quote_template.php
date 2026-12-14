<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Read the file directly so an older production config cache cannot hide it.
        $content = require config_path('crm_quote_sefardi_2026.php');
        $slug = 'carta-naturaleza-sefardi-2026';
        $service = DB::table('servicios')->where('id_hubspot', 'Española Sefardi')->first();
        $service ??= DB::table('servicios')->where('nombre', 'Nacionalidad Española por origen Sefardí')->first();

        DB::transaction(function () use ($content, $slug, $service): void {
            $existing = DB::table('crm_quote_templates')->where('slug', $slug)->first();

            if ($service) {
                // A service has one active template. Keep any older template and its content
                // available for review instead of overwriting it.
                $previous = DB::table('crm_quote_templates')->where('servicio_id', $service->id);
                if ($existing) $previous->where('id', '!=', $existing->id);
                $previous->update(['servicio_id' => null, 'updated_at' => now()]);
            }

            $data = [
                'name' => $content['service_name'].' · oferta 2026',
                'servicio_id' => $service?->id,
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('crm_quote_templates')->where('id', $existing->id)
                    ->update($data + ['revision' => $existing->revision + 1]);
            } else {
                DB::table('crm_quote_templates')->insert($data + ['slug' => $slug, 'created_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // Keep reusable templates and all previously issued quote snapshots.
    }
};
