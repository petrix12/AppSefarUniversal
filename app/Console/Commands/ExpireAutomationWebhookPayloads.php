<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ExpireAutomationWebhookPayloads extends Command
{
    protected $signature = 'automations:expire-webhook-payloads {--write : Limpiar payloads caducados; por defecto solo previsualiza}';

    protected $description = 'Limita la retención de datos de webhook conservando los eventos, estados y claves de idempotencia.';

    public function handle(): int
    {
        if (! Schema::hasTable('automation_webhook_deliveries') || ! Schema::hasTable('automation_runs')) {
            $this->warn('Faltan las tablas de automatizaciones por webhook; no se hicieron cambios.');
            return self::FAILURE;
        }

        $deliveries = DB::table('automation_webhook_deliveries')->whereNotNull('payload')->where('created_at', '<=', now()->subDays(7));
        $runs = DB::table('automation_runs')->where('trigger_event', 'like', 'webhook.%')
            ->whereIn('status', ['completed', 'failed', 'skipped', 'cancelled'])
            ->where('finished_at', '<=', now()->subDays(30))->whereNotNull('context->encrypted_webhook_context');
        $this->line('Payloads de entregas con más de 7 días: '.(clone $deliveries)->count());
        $this->line('Contextos de ejecuciones terminadas con más de 30 días: '.(clone $runs)->count());
        if (! $this->option('write')) {
            $this->info('Previsualización: no se modificaron datos.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($deliveries, $runs): void {
            // Cancel an abandoned delivery before clearing its data so no later job can execute it.
            (clone $deliveries)->where('status', 'accepted')->update([
                'status' => 'expired', 'payload' => null, 'processed_at' => now(), 'updated_at' => now(),
            ]);
            (clone $deliveries)->update(['payload' => null, 'updated_at' => now()]);
            (clone $runs)->update(['context' => '[]', 'updated_at' => now()]);
        });
        $this->info('Payloads caducados limpiados; se conservan eventos, estados e historial.');
        return self::SUCCESS;
    }
}
