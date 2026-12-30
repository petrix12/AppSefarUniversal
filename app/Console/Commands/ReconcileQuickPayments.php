<?php
namespace App\Console\Commands;
use App\Models\QuickPayment;
use App\Services\QuickPaymentCheckout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
class ReconcileQuickPayments extends Command
{
    protected $signature='payments:reconcile-quick';
    protected $description='Verifica pagos rápidos pendientes y reintenta avisos a Administración.';
    public function handle(QuickPaymentCheckout $checkout): int
    {
        if(!Schema::hasTable('quick_payments'))return self::SUCCESS;
        if (app(\App\Services\QuickPaymentBankTransfer::class)->configured()) {
            QuickPayment::where('payment_method', 'bank_transfer')->where('status', 'declared')->whereNull('notification_sent_at')
                ->orderBy('id')->chunkById(100, function ($rows): void {
                    foreach ($rows as $payment) app(\App\Services\QuickPaymentBankTransfer::class)->notify($payment->id);
                });
        }
        if (! $checkout->configured()) return self::SUCCESS;
        if (Schema::hasColumn('quick_payments', 'reconciliation_status')) {
            QuickPayment::where('status', 'paid')->where('stripe_mode', $checkout->mode())
                ->where(fn ($q) => $q->whereNull('factura_id')->orWhereNull('reconciliation_status')->orWhere('reconciliation_status', '!=', 'completed'))
                ->orderBy('reconciliation_checked_at')->orderBy('id')->limit(100)->get()
                ->each(fn ($payment) => $checkout->reconcile($payment->id));
        }
        QuickPayment::where('status','paid')->whereNull('notification_sent_at')->orderBy('id')->chunkById(100,function($rows)use($checkout):void {
            foreach($rows as $payment)$checkout->notify($payment->id);
        });
        QuickPayment::where('status','pending')->where('stripe_mode',$checkout->mode())->whereNotNull('checkout_session_id')
            ->orderBy('last_checked_at')->orderBy('id')->limit(100)->get()->each(function($payment)use($checkout):void {
                try{$checkout->refresh($payment);}catch(\Throwable){/* Keep uncertain payments pending. */}
                finally{$payment->update(['last_checked_at'=>now()]);}
            });
        return self::SUCCESS;
    }
}
