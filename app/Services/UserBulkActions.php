<?php

namespace App\Services;

use App\Models\{Lista, User, UserBulkOperation};
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\{DB, Schema, Validator};
use Illuminate\Validation\{Rule, ValidationException};

class UserBulkActions
{
    public const ACTIONS = ['reassign' => 'Reasignar asesor', 'list' => 'Añadir a una lista', 'export' => 'Exportar selección',
        'block' => 'Bloquear', 'unblock' => 'Desbloquear', 'delete' => 'Eliminar'];
    public const MAX = 100;

    public function allowed(?User $actor, string $entity = 'clients'): bool
    {
        return $actor && !$actor->hasRole('Cliente') && ($actor->hasRole('Administrador') || $actor->isSuperadmin())
            && in_array($entity, ['clients', 'internal'], true) && ($entity !== 'internal' || $actor->isSuperadmin());
    }

    public function authorize(?User $actor, string $entity, ?string $action = null): void
    {
        abort_unless($this->allowed($actor, $entity), 403);
        if ($action !== null) abort_unless(isset(self::ACTIONS[$action]) && ($entity === 'clients' || in_array($action, ['export', 'delete'], true)), 403);
        if (in_array($action, ['block', 'unblock'], true)) abort_unless($actor->hasRole('Administrador'), 403);
    }

    public function selectable(User $target, User $actor): bool
    {
        return $target->id !== $actor->id && !(bool) $target->getRawOriginal('is_superadmin');
    }

    public function targets(User $actor, string $entity, array $ids, bool $lock = false): Collection
    {
        $this->authorize($actor, $entity);
        Validator::make(['selectedIds' => $ids], ['selectedIds' => 'required|array|min:1|max:'.self::MAX,
            'selectedIds.*' => 'required|integer|min:1|distinct'])->validate();
        $query = User::with('roles')->whereIn('id', $ids)->orderBy('id');
        $entity === 'clients' ? $query->clients() : $query->internalUsers();
        app(ClientRestrictionService::class)->scopeVisible($query, $actor);
        if ($lock) $query->lockForUpdate();
        $targets = $query->get();
        if ($targets->count() !== count($ids) || $targets->contains(fn ($user) => !$this->selectable($user, $actor))) {
            throw ValidationException::withMessages(['selectedIds' => 'La selección cambió o incluye cuentas protegidas. Actualiza la página y selecciona de nuevo.']);
        }
        return $targets;
    }

    public function owners(): \Illuminate\Support\Collection
    {
        if (!Schema::hasTable('hubspot_owners') || !Schema::hasTable('hubspot_owner_user')) return collect();
        return User::internalUsers()->join('hubspot_owner_user as hou', 'hou.user_id', '=', 'users.id')
            ->join('hubspot_owners as ho', 'ho.id', '=', 'hou.hubspot_owner_id')->where('ho.active', true)
            ->orderBy('users.name')->get(['users.id', 'users.name', 'hou.hubspot_owner_id']);
    }

    public function lists(): \Illuminate\Support\Collection
    {
        return Schema::hasTable('lists') ? Lista::orderBy('name')->get(['id', 'name']) : collect();
    }

    public function execute(User $actor, string $entity, string $action, array $ids, array $parameters, string $operationId): array
    {
        $this->authorize($actor, $entity, $action);
        abort_if($action === 'export', 422);
        abort_unless(Schema::hasTable('user_bulk_operations'), 503, 'Aplica la migración de acciones masivas antes de ejecutar cambios.');
        Validator::make(['operation' => $operationId], ['operation' => 'required|uuid'])->validate();
        Validator::make(['selectedIds' => $ids], ['selectedIds' => 'required|array|min:1|max:'.self::MAX,
            'selectedIds.*' => 'required|integer|min:1|distinct'])->validate();
        $parameters = $this->parameters($action, $parameters, count($ids));
        $ids = array_map('intval', $ids); sort($ids);
        $hash = hash('sha256', json_encode([$entity, $action, $ids, $parameters], JSON_THROW_ON_ERROR));
        if ($existing = UserBulkOperation::find($operationId)) {
            $this->sameOperation($existing, $actor, $hash);
            if ($existing->completed_at) return $existing->result;
        }
        $beforeBlocks = [];
        if ($action === 'unblock') {
            $this->restrictionTables();
            foreach ($this->targets($actor, $entity, $ids) as $target) {
                app(ClientRestrictionService::class)->assertUnblockAllowed($target);
                $beforeBlocks[$target->id] = $target->accessBlock?->toJson();
            }
        }
        return DB::transaction(function () use ($actor, $entity, $action, $ids, $parameters, $operationId, $hash, $beforeBlocks) {
            $operation = UserBulkOperation::firstOrCreate(['id' => $operationId], ['actor_id' => $actor->id,
                'entity_type' => $entity, 'action' => $action, 'target_ids' => $ids, 'payload_hash' => $hash]);
            $operation = UserBulkOperation::whereKey($operationId)->lockForUpdate()->firstOrFail();
            $this->sameOperation($operation, $actor, $hash);
            if ($operation->completed_at) return $operation->result;
            $targets = $this->targets($actor, $entity, $ids, true);
            $snapshot = $targets->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                'owner_id' => $user->owner_id, 'roles' => $user->getRoleNames()->all()])->all();
            $changed = 0;
            if ($action === 'reassign') {
                $owner = $this->owners()->firstWhere('id', (int) $parameters['owner_id']);
                if (!$owner) throw ValidationException::withMessages(['bulkOwnerId' => 'Selecciona un asesor interno con Owner de HubSpot activo.']);
                $attributes = $this->ownerAttributes($owner->id, $owner->hubspot_owner_id);
                foreach ($targets as $target) {
                    $target->forceFill($attributes);
                    $dirty = $target->isDirty();
                    $target->save();
                    if (Schema::hasColumn('negocios', 'hubspot_owner_id')) DB::table('negocios')->where('user_id', $target->id)->update(['hubspot_owner_id' => $owner->hubspot_owner_id]);
                    if ($dirty) $changed++;
                }
            } elseif ($action === 'list') {
                $list = Lista::whereKey($parameters['list_id'])->lockForUpdate()->first();
                if (!$list) throw ValidationException::withMessages(['bulkListId' => 'La lista seleccionada ya no está disponible.']);
                // Existing contact history on the pivot must remain intact.
                $changed = count($list->users()->syncWithoutDetaching($ids)['attached']);
            } elseif ($action === 'delete') {
                foreach ($targets as $target) {
                    if (!$target->delete()) throw ValidationException::withMessages(['selectedIds' => 'No se pudo eliminar toda la selección. No se aplicaron cambios.']);
                    $changed++;
                }
            } else {
                $this->restrictionTables();
                $restrictions = app(ClientRestrictionService::class);
                foreach ($targets as $target) {
                    if ($action === 'block') {
                        if ($restrictions->block($target, $parameters['reason'], $parameters['explanation'] ?: null,
                            'manual', $operationId, 'Acción masiva de directorio', $actor)) $changed++;
                    } else {
                        if (($beforeBlocks[$target->id] ?? null) !== $target->accessBlock?->toJson()) {
                            throw ValidationException::withMessages(['bulkExplanation' => 'El bloqueo cambió durante la revisión. Vuelve a preparar el desbloqueo.']);
                        }
                        if ($target->accessBlock) { $restrictions->unblock($target, $actor, $parameters['explanation']); $changed++; }
                    }
                }
            }
            $result = ['id' => $operationId, 'action' => $action, 'selected' => count($ids), 'changed' => $changed, 'unchanged' => count($ids) - $changed];
            $operation->update(['details' => ['parameters' => $parameters, 'before' => $snapshot], 'result' => $result, 'completed_at' => now()]);
            return $result;
        });
    }

    public function csv(User $actor, string $entity, array $ids): string
    {
        $targets = $this->targets($actor, $entity, $ids);
        $columns = ['id' => 'ID', 'name' => 'Nombre', 'email' => 'Correo', 'phone' => 'Teléfono'];
        if ($entity === 'clients') $columns += ['passport' => 'Pasaporte', 'servicio' => 'Servicio', 'owner_id' => 'ID asesor'];
        $columns += ['roles' => 'Roles', 'created_at' => 'Fecha de registro'];
        $stream = fopen('php://temp', 'w+'); fwrite($stream, "\xEF\xBB\xBF"); fputcsv($stream, array_values($columns));
        foreach ($targets as $target) {
            $row = [];
            foreach ($columns as $key => $label) {
                $value = $key === 'roles' ? $target->getRoleNames()->implode(', ') : (string) $target->getAttribute($key);
                $row[] = preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $value) ? "'".$value : $value;
            }
            fputcsv($stream, $row);
        }
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
        return $csv;
    }

    private function parameters(string $action, array $parameters, int $count): array
    {
        $rules = match ($action) {
            'reassign' => ['owner_id' => 'required|integer|min:1'],
            'list' => ['list_id' => 'required|integer|min:1'],
            'block' => ['reason' => ['required', Rule::in(array_keys(User::CLIENT_BLOCK_REASONS))], 'explanation' => 'nullable|required_if:reason,other|string|max:2000'],
            'unblock' => ['explanation' => 'required|string|min:10|max:2000'],
            'delete' => ['confirmation' => ['required', Rule::in(['ELIMINAR '.$count])], 'confirmed' => 'accepted'],
        };
        $data = Validator::make($parameters, $rules)->validate();
        foreach (['owner_id', 'list_id'] as $id) if (isset($data[$id])) $data[$id] = (int) $data[$id];
        if (isset($data['confirmed'])) $data['confirmed'] = (bool) $data['confirmed'];
        if (isset($data['explanation'])) $data['explanation'] = trim($data['explanation']);
        if ($action === 'block') $data['explanation'] ??= '';
        if ($action === 'block' && $data['reason'] === 'other' && $data['explanation'] === '') {
            throw ValidationException::withMessages(['bulkExplanation' => 'Describe el motivo del bloqueo.']);
        }
        if ($action === 'unblock' && mb_strlen($data['explanation']) < 10) throw ValidationException::withMessages(['bulkExplanation' => 'Explica la resolución con al menos 10 caracteres.']);
        return $data;
    }

    private function sameOperation(UserBulkOperation $operation, User $actor, string $hash): void
    {
        abort_unless((int) $operation->actor_id === $actor->id && hash_equals($operation->payload_hash, $hash), 409, 'La operación ya existe con otra selección o contenido.');
    }

    private function restrictionTables(): void
    {
        foreach (['user_access_blocks', 'client_restriction_events', 'client_restriction_syncs'] as $table) {
            abort_unless(Schema::hasTable($table), 503, 'Aplica las migraciones de restricciones de representados.');
        }
    }

    private function ownerAttributes(int $id, string $hubspotId): array
    {
        $attributes = ['owner_id' => $id];
        foreach (['hubspot_owner_id' => $hubspotId, 'last_task_reassigned_at' => now(), 'task_reassignment_locked_at' => now(),
            'task_reassignment_locked_owner_id' => $id, 'task_reassignment_locked_hubspot_owner_id' => $hubspotId] as $column => $value) {
            if (Schema::hasColumn('users', $column)) $attributes[$column] = $value;
        }
        return $attributes;
    }
}
