<?php

namespace App\Services;

use App\Models\RoleAiAssistant;
use App\Support\TreenaRoleKnowledge;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TreenaKnowledgeInstaller
{
    public function supportsRole(string $roleName): bool
    {
        return $roleName !== 'Cliente' && array_key_exists($roleName, TreenaRoleKnowledge::entries());
    }

    public function entriesForRole(string $roleName): array
    {
        return TreenaRoleKnowledge::entries()[$roleName] ?? [];
    }

    public function titlesForRole(string $roleName): array
    {
        return array_column($this->entriesForRole($roleName), 'title');
    }

    /** @return array{created:int, updated:int} */
    public function installForAssistant(RoleAiAssistant $assistant): array
    {
        $assistant->loadMissing('role');
        $roleName = (string) $assistant->role?->name;

        if (! $this->supportsRole($roleName)) {
            throw new InvalidArgumentException('No hay una guía verificada para este rol.');
        }

        return DB::transaction(function () use ($assistant, $roleName): array {
            $assistant = RoleAiAssistant::query()->whereKey($assistant->getKey())->lockForUpdate()->firstOrFail();
            $created = 0;
            $updated = 0;

            foreach ($this->entriesForRole($roleName) as $entry) {
                $existing = $assistant->knowledgeEntries()
                    ->where('metadata->source', 'treena_verified_bundle')
                    ->where('metadata->knowledge_key', $entry['key'])
                    ->first();

                $values = [
                    'title' => $entry['title'],
                    'content' => $entry['content'],
                    'metadata' => [
                        'source' => 'treena_verified_bundle',
                        'knowledge_key' => $entry['key'],
                        'version' => 1,
                    ],
                ];

                if ($existing) {
                    // Preserve status so a prior archive decision remains in effect.
                    $existing->update($values);
                    $updated++;
                } else {
                    $assistant->knowledgeEntries()->create($values + ['status' => 'active']);
                    $created++;
                }
            }

            return compact('created', 'updated');
        });
    }
}
