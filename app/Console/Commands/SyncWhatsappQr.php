<?php

namespace App\Console\Commands;

use App\Models\WhatsappQrAccount;
use App\Services\{WhatsappQrGateway, WhatsappQrMessaging};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SyncWhatsappQr extends Command
{
    protected $signature='whatsapp-qr:sync {--write : Importar eventos en la App} {--limit=50}';
    protected $description='Importar conversaciones de números QR habilitados, sin enviar respuestas';

    public function handle(WhatsappQrGateway $gateway,WhatsappQrMessaging $messages): int
    {
        if (!Schema::hasTable('whatsapp_qr_accounts') || !$gateway->ready()) { $this->info('El puente QR no está habilitado.'); return self::SUCCESS; }
        $accounts=WhatsappQrAccount::where('enabled',true)->get();
        if (!$this->option('write')) { $this->info('Números habilitados: '.$accounts->count().'. Sin cambios; usa --write para importar.'); return self::SUCCESS; }
        $failed=false;
        foreach ($accounts as $account) {
            try { $this->info('Cuenta '.$account->id.': '.$messages->sync($account,(int)$this->option('limit')).' mensajes incorporados.'); }
            catch (\Throwable $exception) { $failed=true; $this->warn('Cuenta '.$account->id.': sincronización sin confirmar. Se conserva el cursor.'); }
        }
        return $failed?self::FAILURE:self::SUCCESS;
    }
}
