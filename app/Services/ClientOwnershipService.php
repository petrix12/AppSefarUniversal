<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ClientOwnershipService
{
    public function canAssign(?User $actor, User $client): bool
    {
        if (! $actor || $actor->hasRole('Cliente') || ! $actor->can('crud.users.index') || ! $client->hasRole('Cliente')
            || $client->getRawOriginal('is_superadmin') || $client->roles()->where('name', '!=', 'Cliente')->exists()) return false;
        $visible = app(ClientRestrictionService::class)->scopeVisible(User::whereKey($client->id), $actor);
        $admin = $actor->hasRole('Administrador') || $actor->isSuperadmin();
        if (! $admin && ($actor->roles->pluck('id')->intersect([15, 17])->isNotEmpty() || $actor->hasAnyRole(['Ventas', 'Coordinador']))) {
            $visible->where('owner_id', $actor->id);
        }
        return $visible->exists();
    }

    public function eligibleOwners(): Collection
    {
        if (! Schema::hasTable('hubspot_owner_user') || ! Schema::hasTable('hubspot_owners')) {
            return collect();
        }

        return User::internalUsers()
            ->join('hubspot_owner_user as hou', 'hou.user_id', '=', 'users.id')
            ->join('hubspot_owners as ho', 'ho.id', '=', 'hou.hubspot_owner_id')
            ->when(Schema::hasTable('user_access_blocks'), fn ($query) => $query->whereDoesntHave('accessBlock'))
            ->where('ho.active', true)
            ->whereNotNull('hou.hubspot_owner_id')
            ->whereRaw("TRIM(hou.hubspot_owner_id) <> ''")
            ->orderBy('users.name')
            ->select(['users.id as user_id', 'users.name as user_name', 'users.email as user_email', 'hou.hubspot_owner_id', 'ho.name as hubspot_owner_name'])
            ->get();
    }

    public function assign(User $client, int $ownerUserId, ?int $actorId = null, string $source = 'manual'): object
    {
        if (! $client->hasRole('Cliente')) {
            throw ValidationException::withMessages(['client' => 'Solo se puede asignar propietario a un cliente.']);
        }

        $owner = $this->eligibleOwners()->first(fn ($candidate) => (int) $candidate->user_id === $ownerUserId);
        if (! $owner) {
            throw ValidationException::withMessages(['owner_user_id' => 'El propietario debe estar activo y tener un Owner de HubSpot asociado.']);
        }

        DB::transaction(function () use ($client, $owner, $actorId, $source): void {
            $attributes = ['owner_id' => (int) $owner->user_id];
            if (Schema::hasColumn('users', 'hubspot_owner_id')) {
                $attributes['hubspot_owner_id'] = (string) $owner->hubspot_owner_id;
            }
            foreach ([
                'last_task_reassigned_at' => now(),
                'task_reassignment_locked_at' => now(),
                'task_reassignment_locked_owner_id' => (int) $owner->user_id,
                'task_reassignment_locked_hubspot_owner_id' => (string) $owner->hubspot_owner_id,
            ] as $column => $value) {
                if (Schema::hasColumn('users', $column)) $attributes[$column] = $value;
            }
            $client->forceFill($attributes)->save();

            if (Schema::hasTable('negocios') && Schema::hasColumn('negocios', 'hubspot_owner_id')) {
                DB::table('negocios')->where('user_id', $client->id)->update(['hubspot_owner_id' => (string) $owner->hubspot_owner_id]);
            }
        });

        Log::info('Propietario de cliente actualizado desde COS', [
            'client_id' => $client->id,
            'new_owner_user_id' => (int) $owner->user_id,
            'new_hubspot_owner_id' => (string) $owner->hubspot_owner_id,
            'changed_by_user_id' => $actorId,
            'source' => $source,
        ]);

        return $owner;
    }

    public function assignRandom(User $client, ?int $actorId = null): object
    {
        $owners = $this->eligibleOwners();
        if ($owners->isEmpty()) {
            throw ValidationException::withMessages(['owner_user_id' => 'No hay propietarios activos de HubSpot disponibles.']);
        }

        return $this->assign($client, (int) $owners->random()->user_id, $actorId, 'random');
    }
}
