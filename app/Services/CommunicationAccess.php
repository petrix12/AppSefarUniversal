<?php
namespace App\Services;
use App\Models\{User, CommunicationThread};
use Illuminate\Support\Facades\Schema;
class CommunicationAccess
{
    public function administrator(User $user): bool { return !$user->hasRole('Cliente') && ($user->hasRole('Administrador') || $user->can('administrador') || $user->isSuperadmin()); }
    public function allowed(User $user): bool
    {
        return !$user->hasRole('Cliente') && ($this->administrator($user) || $user->can('crud.users.index') || $user->can('users.viewlist')
            || (Schema::hasColumn('users','owner_id') && $user->customers()->exists()) || (Schema::hasTable('leads') && $user->assignedLeads()->exists()));
    }
    public function client(User $actor, User $client): bool
    {
        return $client->hasRole('Cliente') && $this->allowed($actor)
            && ($this->administrator($actor) || (int) $client->owner_id === (int) $actor->id);
    }

    public function scope($query, User $actor)
    {
        if ($this->administrator($actor)) return $query;
        return $query->where(fn ($q) => $q->whereHas('client', fn ($c) => $c->where('owner_id',$actor->id))
            ->orWhereHas('lead', fn ($l) => $l->where('user_id',$actor->id)));
    }
    public function thread(User $actor, CommunicationThread $thread): void
    {
        abort_unless($this->allowed($actor) && $this->scope(CommunicationThread::whereKey($thread->id),$actor)->exists(),403);
    }
}
