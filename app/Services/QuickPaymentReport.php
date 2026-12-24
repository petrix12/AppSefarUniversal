<?php

namespace App\Services;

use App\Models\{QuickPayment, User};
use Illuminate\Database\Eloquent\Builder;

class QuickPaymentReport
{
    public function query(User $actor): Builder
    {
        $restrictions = app(ClientRestrictionService::class);
        $visible = $restrictions->scopeVisible(User::query(), $actor)->select('id');
        $query = QuickPayment::with('invoice.compras')->where('status', 'paid')->where('stripe_mode', app(QuickPaymentCheckout::class)->mode())
            ->where(fn ($query) => $query->whereNull('matched_client_id')->orWhereIn('matched_client_id', $visible));
        // Unmatched encrypted identities cannot be scoped in SQL. Only reviewers may export them.
        if (! $restrictions->canReview($actor)) $query->whereNotNull('matched_client_id');
        return $query;
    }

    public function row(QuickPayment $payment): array
    {
        $details = $payment->payment_details ?? [];
        $receipt = $payment->invoice?->compras->firstWhere('source', 'quick_payment');
        $monday = data_get($receipt?->metadata, 'crm_payment_sync.providers.monday', []);
        $updated = collect([$payment->updated_at, $receipt?->updated_at])->filter()->sortBy(fn ($date) => $date->timestamp)->last();
        return [
            'id' => $payment->id, 'reference' => $payment->uuid,
            'stripe_payment_intent' => $payment->payment_intent_id,
            'payer_name' => $payment->payer_name, 'payer_email' => $payment->payer_email,
            'beneficiary_type' => $details['beneficiary_type'] ?? null,
            'beneficiary_name' => $details['beneficiary_name'] ?? null,
            'beneficiary_email' => $details['beneficiary_email'] ?? null,
            'service' => $details['service_label'] ?? null, 'payment_kind' => $details['payment_kind'] ?? null,
            'concept' => $payment->payment_concept, 'quote_reference' => $details['quote_reference'] ?? null,
            'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
            'status' => $payment->status, 'paid_at' => $payment->paid_at?->toIso8601String(),
            'client_id' => $payment->matched_client_id, 'invoice_id' => $payment->factura_id,
            'reconciliation_status' => $payment->reconciliation_status,
            'notification_sent_at' => $payment->notification_sent_at?->toIso8601String(),
            'notification_failed' => $payment->notification_failed,
            'monday_status' => $monday['status'] ?? null, 'monday_item_id' => $monday['monday_item_id'] ?? null,
            'updated_at' => $updated?->toIso8601String(),
        ];
    }
}
