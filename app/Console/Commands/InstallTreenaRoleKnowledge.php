<?php

namespace App\Console\Commands;

use App\Models\RoleAiAssistant;
use App\Services\TreenaKnowledgeInstaller;
use App\Support\TreenaRoleKnowledge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

class InstallTreenaRoleKnowledge extends Command
{
    protected $signature = 'role-ai:install-treena-knowledge {--apply : Install or refresh the bundled entries in a local/testing database}';

    protected $description = 'Preview or install verified bundled Treena knowledge for configured roles';

    public function handle(TreenaKnowledgeInstaller $installer): int
    {
        foreach (['roles', 'role_ai_assistants', 'role_ai_knowledge_entries'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Falta la tabla requerida {$table}; no se hicieron cambios.");

                return self::FAILURE;
            }
        }

        if ($this->option('apply') && ! app()->environment('local', 'testing')) {
            $this->error('La instalación solo se permite en entornos local o testing.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $bundles = array_fill_keys(array_keys(TreenaRoleKnowledge::entries()), true);
        $roles = Role::query()->whereIn('name', array_keys($bundles))->orderBy('name')->get();

        if ($roles->isEmpty()) {
            $this->warn('No se encontraron roles del paquete; no se hicieron cambios.');

            return self::SUCCESS;
        }

        $this->info($apply ? 'Instalando conocimiento verificado de Treena:' : 'Previsualización; no se hicieron cambios:');

        foreach ($roles as $role) {
            $entries = $installer->entriesForRole($role->name);
            $assistant = RoleAiAssistant::query()->where('role_id', $role->id)->first();
            $createCount = 0;
            $updateCount = 0;

            foreach ($entries as $entry) {
                $existing = $assistant?->knowledgeEntries()
                    ->where('metadata->source', 'treena_verified_bundle')
                    ->where('metadata->knowledge_key', $entry['key'])
                    ->first();

                if ($existing) {
                    $updateCount++;
                } else {
                    $createCount++;
                }
            }

            $missingAssistant = ! $assistant;
            $suffix = $missingAssistant ? '; sin asistente existente, se omite para no ampliar acceso' : '';
            $this->line(sprintf('%s: %d entradas (%d nuevas, %d existentes)%s', $role->name, count($entries), $createCount, $updateCount, $suffix));

            if (! $apply || $missingAssistant) {
                continue;
            }

            $result = $installer->installForAssistant($assistant);
            $this->line(sprintf('  Instaladas: %d nuevas, %d actualizadas', $result['created'], $result['updated']));
        }

        return self::SUCCESS;
    }
}
