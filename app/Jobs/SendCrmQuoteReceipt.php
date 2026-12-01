<?php

namespace App\Jobs;

use App\Mail\CrmQuoteReceiptMail;
use App\Models\CrmQuotePaymentOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Facades\{DB, Mail};

class SendCrmQuoteReceipt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 90;

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        $order = DB::transaction(function () {
            $order = CrmQuotePaymentOrder::whereKey($this->orderId)->lockForUpdate()->first();
            if (!$order || $order->status !== 'paid' || $order->receipt_status !== 'pending') return null;
            if ($order->quote->profile->delivery_provider==='ses' && !app(\App\Services\AppMailSettings::class)->sesReady()) return null;
            $order->update(['receipt_status'=>'sending']);
            return $order;
        });
        if (!$order) return;
        try {
            $mailer=Mail::getFacadeRoot();
            if ($order->quote->profile->delivery_provider==='ses') {
                $mailer=app(\Illuminate\Mail\MailManager::class)->build(['transport'=>'app-mail','provider_override'=>'ses']);
                $ses=app(\App\Services\AppMailSettings::class)->ses();
                $mailer->alwaysFrom($ses['from_email'],$ses['from_name']??'Sefar Universal');
            }
            $sent = $mailer->to($order->snapshot['recipient_email'] ?? $order->user?->email)->send(new CrmQuoteReceiptMail($order));
            $order->update(['receipt_status'=>$sent ? 'sent' : 'blocked', 'receipt_sent_at'=>$sent ? now() : null]);
        } catch (\Throwable) {
            // An ambiguous provider result must never resend the same receipt automatically.
            $order->update(['receipt_status'=>'uncertain']);
        }
    }
}
