<?php

namespace App\Console\Commands;

use App\Models\{Compras, Factura};
use App\Services\Payments\MondayCosSaleService;
use Illuminate\Console\Command;

class SyncCosMondaySales extends Command
{
    protected $signature = 'cos:sync-monday-sales {--invoice=* : ID de comprobante confirmado; puede repetirse} {--pending : Solo registros ya encolados} {--limit=10 : Máximo de pendientes} {--check-remote : Comprobar Monday en modo de solo lectura} {--write : Registrar los pagos en Monday}';
    protected $description = 'Recupera ventas COS para conciliación en Monday sin repetir pagos registrados';

    public function handle(MondayCosSaleService $sales): int
    {
        $ids = $this->option('invoice');
        if ((!$ids && !$this->option('pending')) || ($ids && $this->option('pending'))
            || collect($ids)->contains(fn ($id) => !ctype_digit((string) $id) || (int) $id < 1)) {
            $this->error('Indique --invoice=ID o --pending.'); return self::FAILURE;
        }
        $invoices = Factura::query();
        if ($ids) $invoices->whereIn('id', $ids);
        else $invoices->whereIn('hash_factura', Compras::query()
            ->whereIn('metadata->crm_payment_sync->providers->monday->status', ['pending', 'retry', 'processing'])
            ->where(fn ($q) => $q->whereNull('metadata->crm_payment_sync->providers->monday->lease_until')->orWhere('metadata->crm_payment_sync->providers->monday->lease_until', '<=', now()->toIso8601String()))
            ->where(fn ($q) => $q->whereNull('metadata->crm_payment_sync->providers->monday->next_attempt_at')->orWhere('metadata->crm_payment_sync->providers->monday->next_attempt_at', '<=', now()->toIso8601String()))
            ->select('hash_factura'))->limit(max(1, min(50, (int) $this->option('limit'))));
        $invoices = $invoices->orderBy('id')->get();
        if ($ids && $invoices->count() !== count(array_unique($ids))) { $this->error('No se encontraron todos los comprobantes.'); return self::FAILURE; }
        $failed = false;
        foreach ($invoices as $invoice) {
            try {
                $context = $sales->context($invoice);
                if ($this->option('write')) {
                    $status = $sales->process($invoice, (bool) $ids);
                    $state = data_get($context['anchor']->fresh()->metadata, 'crm_payment_sync.providers.monday', []);
                    $this->line('Comprobante '.$invoice->id.' · Monday: '.$status.' · Elemento: '.($state['monday_item_id'] ?? 'sin confirmar'));
                    if ($status !== 'synced') { $failed = true; $this->warn($state['last_error'] ?? 'El registro sigue pendiente.'); }
                } else {
                    $result = ['invoice_id' => $invoice->id, 'amount' => $context['amount'], 'currency' => 'EUR',
                        'board_id' => $context['board_id'], 'group_id' => $context['group_id'],
                        'state' => data_get($context['anchor']->metadata, 'crm_payment_sync.providers.monday.status', 'sin programar')];
                    if ($this->option('check-remote')) $result['existing_monday_item_id'] = $sales->findExisting($context);
                    $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                }
            } catch (\Throwable $exception) {
                $failed = true;
                $this->error('Comprobante '.$invoice->id.': '.($exception instanceof \App\Services\Payments\PaymentSyncReviewException
                    ? $exception->getMessage() : 'No se pudo completar la comprobación de Monday.'));
            }
        }
        if (!$this->option('write')) $this->info('Solo lectura. No se crearon registros ni se modificaron pagos.');
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
