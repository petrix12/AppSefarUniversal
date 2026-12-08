<?php

namespace App\Console\Commands;

use App\Models\AutomationAction;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Services\HubspotObjectRecordStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only local inventory for the HubSpot commercial migration. */
class HubspotCommercialReadiness extends Command
{
    protected $signature = 'crm:hubspot-commercial-readiness {--workflow-export= : Ruta de un JSON local exportado desde HubSpot para analizar workflows sin importarlos}';

    protected $description = 'Inventaría leads y automatizaciones locales para preparar la migración comercial; no consulta APIs.';

    public function handle(): int
    {
        $this->info('Preparación comercial HubSpot → App · solo datos locales, sin llamadas externas');
        $this->leadInventory();
        $this->newLine();
        $this->workflowInventory();
        if (filled($this->option('workflow-export'))) {
            $this->workflowExportPreview((string) $this->option('workflow-export'));
        }

        return self::SUCCESS;
    }

    private function leadInventory(): void
    {
        $this->info('Contactos / leads');
        if (! Schema::hasTable('leads') || ! Schema::hasTable('users')) {
            $this->warn('No se puede conciliar: faltan las tablas leads o users.');
            return;
        }

        $contactsTable = HubspotObjectRecordStore::tableFor('contacts');
        $contactQuery = Schema::hasTable($contactsTable)
            ? DB::table($contactsTable)->where('provider', 'hubspot')
            : (Schema::hasTable('crm_object_mirrors')
                ? DB::table('crm_object_mirrors')->where('provider', 'hubspot')->where('object_type', 'contacts')
                : null);
        if (! $contactQuery) {
            $this->warn('No hay tabla de snapshots de contactos; importe localmente los snapshots antes de conciliar.');
            return;
        }

        $contacts = (clone $contactQuery)->where('archived', false)->count();
        $archived = (clone $contactQuery)->where('archived', true)->count();
        $dealContactIds = [];
        $hasAssociations = Schema::hasTable('crm_object_associations');
        if ($hasAssociations) {
            $dealContactIds = DB::table('crm_object_associations')->where('provider', 'hubspot')->where('active', true)
                ->where('from_object_type', 'contacts')->where('to_object_type', 'deals')
                ->pluck('from_external_id')->map(fn ($id) => (string) $id)->unique()->all();
            $dealContactIds = array_values(array_unique(array_merge($dealContactIds,
                DB::table('crm_object_associations')->where('provider', 'hubspot')->where('active', true)
                    ->where('from_object_type', 'deals')->where('to_object_type', 'contacts')
                    ->pluck('to_external_id')->map(fn ($id) => (string) $id)->all())));
        }
        $linkedLeadIds = DB::table('leads')->whereNotNull('hubspot_id')->where('hubspot_id', '!=', '')->pluck('hubspot_id')->map(fn ($id) => (string) $id)->unique()->all();
        $linkedClientIds = $this->linkedClientIds();
        $linkedInternalIds = $this->linkedInternalIds();
        $linkedUserIds = Schema::hasColumn('users', 'hs_id')
            ? DB::table('users')->whereNotNull('hs_id')->where('hs_id', '!=', '')->pluck('hs_id')->map(fn ($id) => (string) $id)->unique()->all()
            : [];
        $contactIds = (clone $contactQuery)->where('archived', false)->pluck('external_id')->map(fn ($id) => (string) $id)->all();
        $withDeals = count(array_intersect($contactIds, $dealContactIds));
        $withoutDeals = max(0, count($contactIds) - $withDeals);
        $overlap = count(array_intersect($linkedLeadIds, $linkedUserIds));
        $pendingReviews = Schema::hasTable('crm_identity_reviews')
            ? DB::table('crm_identity_reviews')->where('provider', 'hubspot')->where('object_type', 'contacts')->where('status', 'pending')->count()
            : 0;
        $duplicateLeadIds = DB::table('leads')->whereNotNull('hubspot_id')->where('hubspot_id', '!=', '')
            ->select('hubspot_id')->groupBy('hubspot_id')->havingRaw('COUNT(*) > 1')->get()->count();

        $this->table(['Inventario local', 'Cantidad'], [
            ['Snapshots de contactos activos', $contacts],
            ['Snapshots archivados (no clasificables como leads activos)', $archived],
            ['Contactos activos con asociación local a negocio (candidatos cliente)', $withDeals],
            [$hasAssociations ? 'Contactos activos sin asociación local a negocio (candidatos lead)' : 'Contactos activos sin clasificación (no hay tabla de asociaciones)', $hasAssociations ? $withoutDeals : 'no disponible'],
            ['Leads locales abiertos', DB::table('leads')->where('estado', Lead::STATUS_OPEN)->count()],
            ['Leads locales vinculados por HubSpot ID', count(array_intersect($contactIds, $linkedLeadIds))],
            ['Contactos vinculados a clientes locales', count(array_intersect($contactIds, $linkedClientIds))],
            ['Contactos vinculados a usuarios internos', count(array_intersect($contactIds, $linkedInternalIds))],
            ['IDs presentes simultáneamente en leads y users', $overlap],
            ['Grupos de IDs duplicados en leads', $duplicateLeadIds],
            ['Revisiones de identidad pendientes', $pendingReviews],
        ]);
        foreach ([
            'contactos_activos' => $contacts,
            'contactos_con_negocio' => $withDeals,
            'contactos_sin_negocio' => $hasAssociations ? (string) $withoutDeals : 'no_disponible',
            'leads_vinculados' => count(array_intersect($contactIds, $linkedLeadIds)),
            'clientes_vinculados' => count(array_intersect($contactIds, $linkedClientIds)),
            'usuarios_internos_vinculados' => count(array_intersect($contactIds, $linkedInternalIds)),
            'ids_cruzados_leads_users' => $overlap,
            'grupos_ids_lead_duplicados' => $duplicateLeadIds,
            'revisiones_pendientes' => $pendingReviews,
        ] as $metric => $value) {
            $this->line($metric.'='.$value);
        }
        $this->comment('“Candidato” usa únicamente asociaciones conservadas localmente; asociaciones incompletas pueden cambiar la clasificación. Los conteos no prueban paridad en vivo.');
        $this->comment('La identidad ambigua requiere crm:hubspot-identity-reviews; este comando no crea ni modifica leads.');
    }

    private function workflowInventory(): void
    {
        $this->info('Workflows / automatizaciones');
        if (! Schema::hasTable('automation_rules') || ! Schema::hasTable('automation_actions')) {
            $this->warn('No se puede inventariar el motor local: faltan las tablas de automatizaciones.');
            return;
        }

        $rules = AutomationRule::query()->with('actions')->orderBy('id')->get();
        $rows = $rules->map(function (AutomationRule $rule): array {
            $types = $rule->actions->pluck('action_type')->unique()->values();
            $supported = $types->every(fn (string $type) => in_array($type, AutomationAction::TYPES, true));
            return [
                $rule->id,
                $rule->is_active ? 'activa' : 'inactiva',
                $rule->trigger_type,
                $rule->trigger_event ?: '—',
                $types->implode(', ') ?: 'sin acciones',
                $supported ? 'mapeable a motor local' : 'requiere diseño',
            ];
        });
        $this->table(['Regla local', 'Estado', 'Disparador', 'Evento', 'Acciones locales', 'Lectura de migración'], $rows->all());

        $this->line('Mappings que puede representar el motor local: eventos internos, cron y vencimiento de campo; acciones create_task, notify_user, set_custom_field y move_workflow.');
        $this->line('Sin equivalente demostrado: envío de correo/mensajes externo, ramas condicionales, esperas/delays, inscripción y reinscripción, listas/audiencias y acciones de proveedores.');
        $this->line('No existe en el repositorio una exportación/snapshot de definiciones de workflows de HubSpot; sus disparadores, filtros, delays y acciones no se pueden conciliar todavía.');
        $this->warn('Una regla local no equivale automáticamente a un workflow de HubSpot. Importar requiere revisión funcional y pruebas; las reglas importadas deben permanecer inactivas hasta aprobación explícita.');
        $this->comment('El inventario solo lee configuración local y no activa, encola ni ejecuta automatizaciones.');
    }

    private function linkedClientIds(): array
    {
        if (! Schema::hasColumn('users', 'hs_id') || ! Schema::hasTable('model_has_roles') || ! Schema::hasTable('roles')) return [];
        return \App\Models\User::query()->clients()->whereNotNull('hs_id')->where('hs_id', '!=', '')
            ->distinct()->pluck('hs_id')->map(fn ($id) => (string) $id)->all();
    }

    private function linkedInternalIds(): array
    {
        if (! Schema::hasColumn('users', 'hs_id') || ! Schema::hasTable('model_has_roles') || ! Schema::hasTable('roles')) return [];
        return \App\Models\User::query()->internalUsers()->whereNotNull('hs_id')->where('hs_id', '!=', '')
            ->distinct()->pluck('hs_id')->map(fn ($id) => (string) $id)->all();
    }

    private function workflowExportPreview(string $path): void
    {
        $this->newLine();
        $this->info('Preview de exportación local de workflows HubSpot');
        if (! is_file($path) || ! is_readable($path)) {
            $this->warn('No se puede leer la ruta indicada; no se importó ningún workflow.');
            return;
        }
        if (filesize($path) > 10 * 1024 * 1024) {
            $this->warn('El archivo supera el límite local de 10 MB; no se analizó ni importó.');
            return;
        }
        try {
            $payload = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $this->warn('El archivo no contiene JSON válido; no se importó ningún workflow.');
            return;
        }
        $workflows = is_array($payload) ? ($payload['results'] ?? $payload['workflows'] ?? null) : null;
        if (! is_array($workflows)) {
            $this->warn('Formato no reconocido: se esperaba una lista en results o workflows. No se importó nada.');
            return;
        }
        $rows = [];
        $unsupportedSummaries = [];
        $missingActionDefinitions = [];
        foreach ($workflows as $workflow) {
            if (! is_array($workflow)) continue;
            $id = $workflow['id'] ?? 'sin ID';
            $rawId = is_string($id) || is_int($id) ? (string) $id : 'invalid_ID';
            $workflowId = mb_substr(preg_replace('/[^A-Za-z0-9_.:-]/', '_', $rawId) ?: 'sin_ID', 0, 80);
            $actions = $workflow['actions'] ?? data_get($workflow, 'definition.actions', []);
            $actions = is_array($actions) ? $actions : [];
            $types = collect($actions)->map(function ($action): string {
                $type = is_array($action) ? ($action['type'] ?? $action['actionType'] ?? 'unknown') : 'unknown';
                $raw = is_string($type) || is_int($type) ? (string) $type : 'unknown';
                $safe = strtoupper(preg_replace('/[^A-Za-z0-9_.:-]/', '_', $raw) ?? 'unknown');
                return mb_substr($safe !== '' ? $safe : 'unknown', 0, 80);
            })->unique()->values();
            $unsupported = $types->reject(fn ($type) => in_array(strtoupper($type), ['CREATE_TASK', 'SET_PROPERTY'], true));
            if ($unsupported->isNotEmpty()) {
                $unsupportedSummaries[] = $workflowId.': '.$unsupported->implode(', ');
            }
            $recognizedCandidate = $types->isNotEmpty() && $unsupported->isEmpty();
            if ($types->isEmpty()) $missingActionDefinitions[] = $workflowId;
            $rows[] = [
                $workflowId,
                ! empty($workflow['isEnabled']) || ! empty($workflow['enabled']) ? 'activa en origen' : 'inactiva en origen',
                $types->implode(', ') ?: 'sin acciones detectadas',
                $types->isEmpty() ? 'sin definicion de acciones reconocible' : ($recognizedCandidate ? 'candidato; requiere revision' : 'unsupported: '.$unsupported->implode(', ')),
            ];
            if ($recognizedCandidate) $this->line('Workflow '.$workflowId.': acciones candidatas; requiere revisión manual, no se importará ni activará.');
        }
        $this->table(['Workflow ID', 'Estado en exportación', 'Tipos de acción', 'Evaluación local'], $rows);
        foreach ($unsupportedSummaries as $summary) $this->line('Acciones sin mapping local comprobado · '.$summary);
        foreach ($missingActionDefinitions as $workflowId) $this->line('Workflow '.$workflowId.': sin definición de acciones reconocible.');
        $this->line('CREATE_TASK y SET_PROPERTY solo son candidatos, sin equivalencia funcional probada; requieren revisar filtros, ramas, delays, inscripción y semántica de campos.');
        $this->warn('Preview únicamente: preserva el JSON original, no guarda ni activa reglas locales y no ejecuta acciones.');
    }
}
