<?php

namespace App\Console\Commands;

use App\Services\OrganizationReadiness;
use Illuminate\Console\Command;

class OrganizationReadinessReport extends Command
{
    protected $signature = 'organization:readiness {--json : Emitir un diagnóstico estructurado sin datos personales}';

    protected $description = 'Revisa perfiles, vacantes y preparación de indicadores desde datos locales, sin modificar cuentas ni consultar APIs.';

    public function handle(OrganizationReadiness $readiness): int
    {
        $report = $readiness->report();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } elseif (! $report['available']) {
            $this->error('Faltan tablas: '.implode(', ', $report['missing_tables']));
        } else {
            $this->info('Organigrama e indicadores · diagnóstico local de solo lectura');
            $this->table(['Cargo', 'Perfil', 'HubSpot', 'Monday', 'Teamleader'], array_map(fn ($row) => [
                $row['position_id'].' · '.$row['title'], $row['state'],
                $row['identities']['hubspot'], $row['identities']['monday'], $row['identities']['teamleader'],
            ], $report['positions']));
            $this->line('linked: perfil interno asociado; provisional: nombre sin cuenta; vacant: cargo por cubrir; invalid_account: revisar vínculo.');
            $this->line('configured: ID local registrado; missing: falta ID; orphaned: ID externo sin perfil interno.');
            $this->warn('Las asociaciones y tablas locales no prueban sincronización completa ni identidad externa confirmada. No se creó ni modificó ninguna cuenta.');
        }

        return $report['available'] ? self::SUCCESS : self::FAILURE;
    }
}
