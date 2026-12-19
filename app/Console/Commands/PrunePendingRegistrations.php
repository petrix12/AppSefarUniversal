<?php

namespace App\Console\Commands;

use App\Models\PendingRegistration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PrunePendingRegistrations extends Command
{
    protected $signature = 'registrations:prune-pending';
    protected $description = 'Elimina confirmaciones de registro caducadas sin modificar usuarios.';

    public function handle(): int
    {
        $count = Schema::hasTable('pending_registrations') ? PendingRegistration::where('expires_at', '<=', now())->delete() : 0;
        $this->info('Registros pendientes eliminados: '.$count);
        return self::SUCCESS;
    }
}
