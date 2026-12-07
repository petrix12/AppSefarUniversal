<?php

namespace App\Console\Commands;

use App\Models\BrightbeanMessage;
use App\Services\CommunicationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ImportCommunicationHistory extends Command
{
    protected $signature = 'communications:import-history {--after=0 : ID local desde el que continuar} {--limit=100} {--write : Copiar el historial de BrightBean a Comunicaciones}';

    protected $description = 'Previsualiza o incorpora mensajes ya sincronizados de BrightBean, sin enviar comunicaciones';

    public function handle(CommunicationService $communications): int
    {
        if (!$communications->ready() || !Schema::hasTable('brightbean_messages')) {
            $this->warn('Aplica las migraciones de Comunicaciones y BrightBean.');
            return self::FAILURE;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));
        $channels = array_values(array_diff(array_keys(config('communications.channels', [])), ['email']));
        $messages = BrightbeanMessage::where('id', '>', max(0, (int) $this->option('after')))
            ->whereIn('platform', $channels)->where('internal', false)->orderBy('id')->limit($limit)->get();

        if ($this->option('write')) {
            foreach ($messages as $message) $communications->syncBrightbean($message);
        }

        $this->info(($this->option('write') ? 'Mensajes incorporados: ' : 'Mensajes disponibles: ').$messages->count());
        if ($messages->isNotEmpty()) $this->line('Para continuar: --after='.$messages->last()->id);
        $this->line('No se envían correos, respuestas con IA ni mensajes por los canales.');
        return self::SUCCESS;
    }
}
