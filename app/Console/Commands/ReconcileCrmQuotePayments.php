<?php

namespace App\Console\Commands;

use App\Jobs\SendCrmQuoteReceipt;
use App\Models\CrmQuotePaymentOrder;
use App\Services\CrmQuoteCheckout;
use Illuminate\Console\Command;

class ReconcileCrmQuotePayments extends Command
{
    protected $signature = 'quotes:reconcile-payments';
    protected $description = 'Comprueba pagos de presupuestos existentes y recupera comprobantes pendientes sin crear nuevos cobros';

    public function handle(CrmQuoteCheckout $checkout): int
    {
        $checked = 0; $failed = 0;
        CrmQuotePaymentOrder::whereIn('status',['pending','uncertain','canceling'])->whereNotNull('payment_intent_id')
            ->where('payment_started_at','>=',now()->subDays(7))->orderBy('id')->chunkById(100, function ($orders) use ($checkout,&$checked,&$failed) {
                foreach ($orders as $order) {
                    try { $checkout->verify($order->quote,$order->uuid); $checked++; } catch (\Throwable) { $failed++; }
                }
            });
        CrmQuotePaymentOrder::where('status','paid')->where('receipt_status','pending')->chunkById(100, function ($orders) use (&$failed) {
            foreach ($orders as $order) {
                try { SendCrmQuoteReceipt::dispatch($order->id); } catch (\Throwable) { $failed++; }
            }
        });
        $this->info("Pagos comprobados: {$checked}. Revisiones pendientes: {$failed}.");
        return self::SUCCESS;
    }
}
