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
        if(!Schema::hasTable('quick_payments')||!$checkout->configured())return self::SUCCESS;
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
