<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AssignClientRole extends Command
{
    protected $signature = 'users:assign-client-role';
    protected $description = 'Asignar rol Representado a usuarios sin roles, excluyendo superadministradores';

    public function handle()
    {
        $role = Role::where('name', 'Cliente')->where('guard_name', 'web')->first();

        if (!$role) {
            $this->error('El rol Representado no está configurado para la aplicación web.');
            return self::FAILURE;
        }

        $users = User::doesntHave('roles');
        if (Schema::hasColumn('users', 'is_superadmin')) {
            $users->where(fn ($query) => $query->whereNull('is_superadmin')->orWhere('is_superadmin', false));
        }

        $count = 0;

        foreach ($users->lazyById(200) as $user) {
            $assigned = DB::transaction(function () use ($user, $role): bool {
                $current = User::lockForUpdate()->find($user->id);
                if (! $current || $current->getAttribute('is_superadmin') || $current->roles()->exists()) {
                    return false;
                }
                $current->assignRole($role);
                return true;
            });
            if (! $assigned) continue;
            $count++;
            $this->line("Rol representado asignado a: {$user->id} - {$user->email}");
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info("Se asignó el rol representado a {$count} usuarios sin roles.");

        return self::SUCCESS;
    }
}
