<?php

namespace App\Services;

use App\Models\{QuickPayment, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class QuickPaymentReport
{
    public function query(User $actor): Builder
    {
        $restrictions = app(ClientRestrictionService::class);
        $visible = $restrictions->scopeVisible(User::query(), $actor)->select('id');
        $query = QuickPayment::with('invoice.compras')->where('status', 'paid')->where('stripe_mode', app(QuickPaymentCheckout::class)->mode())
            ->where(fn ($query) => $query->whereNull('matched_client_id')->orWhereIn('matched_client_id', $visible));
        if (Schema::hasTable('quick_payment_allocations')) $query->with('allocations.invoice.compras');
        // Unmatched encrypted identities cannot be scoped in SQL. Only reviewers may export them.
        if (! $restrictions->canReview($actor)) $query->whereNotNull('matched_client_id');
        return $query;
    }

    public function row(QuickPayment $payment): array
    {
        $details = $payment->payment_details ?? [];
        $receipt = $payment->invoice?->compras->firstWhere('source', 'quick_payment');
        $monday = data_get($receipt?->metadata, 'crm_payment_sync.providers.monday', []);
        $dates = collect([$payment->updated_at, $receipt?->updated_at]);
        $beneficiaries = [];
        if (data_get($details, 'beneficiary_type') === 'group' && Schema::hasTable('quick_payment_allocations')) {
            foreach ($payment->allocations as $allocation) {
                $allocationReceipt = $allocation->invoice?->compras->firstWhere('source', 'quick_payment');
                $state = data_get($allocationReceipt?->metadata, 'crm_payment_sync.providers.monday', []);
                $dates->push($allocation->updated_at, $allocationReceipt?->updated_at);
                $beneficiaries[] = [
                    'position' => $allocation->position, 'name' => data_get($allocation->beneficiary_details, 'name'),
                    'email' => data_get($allocation->beneficiary_details, 'email'), 'amount_minor' => $allocation->amount_minor,
                    'client_id' => $allocation->matched_client_id, 'invoice_id' => $allocation->factura_id,
                    'reconciliation_status' => $allocation->reconciliation_status,
                    'monday_status' => $state['status'] ?? null, 'monday_item_id' => $state['monday_item_id'] ?? null,
                ];
            }
            $statuses = collect($beneficiaries)->pluck('monday_status');
            $monday = ['status' => $statuses->isNotEmpty() && $statuses->every(fn ($status) => $status === 'synced') ? 'synced' : 'pending'];
        }
        $updated = $dates->filter()->sortBy(fn ($date) => $date->timestamp)->last();
        return [
            'id' => $payment->id, 'reference' => $payment->uuid,
            'stripe_payment_intent' => $payment->payment_intent_id,
            'payer_name' => $payment->payer_name, 'payer_email' => $payment->payer_email,
            'beneficiary_type' => $details['beneficiary_type'] ?? null,
            'beneficiary_name' => $details['beneficiary_name'] ?? null,
            'beneficiary_email' => $details['beneficiary_email'] ?? null,
            'beneficiaries' => $beneficiaries,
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
