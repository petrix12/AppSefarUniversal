<?php

namespace App\Services;

use App\Models\QuickPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class QuickPaymentAccounting
{
    public function __construct(private QuickPaymentStripeGateway $stripe) {}

    public function enrich(QuickPayment $payment): QuickPayment
    {
        if (! Schema::hasColumn('quick_payments', 'payment_details')
            || data_get($payment->payment_details, 'stripe_accounting.retrieved_at')) {
            return $payment;
        }

        $modeMatches = preg_match('/^(?:sk|rk)_(live|test)_/', (string) config('services.stripe.secret'), $mode)
            && $mode[1] === $payment->stripe_mode;
        if ($payment->status !== 'paid' || ! $modeMatches
            || ! preg_match('/^pi_[A-Za-z0-9]+$/D', (string) $payment->payment_intent_id)) {
            throw new RuntimeException('El pago no permite recuperar sus datos contables.');
        }

        // Retrieve after confirmation so a Stripe outage only postpones the notification.
        $intent = $this->stripe->retrievePaymentIntent($payment->payment_intent_id, $payment->checkout_ui === 'elements');
        $charge = $intent['latest_charge'] ?? null;
        if (($intent['object'] ?? null) !== 'payment_intent'
            || ($intent['id'] ?? null) !== $payment->payment_intent_id
            || ($intent['status'] ?? null) !== 'succeeded'
            || ($intent['livemode'] ?? null) !== ($payment->stripe_mode === 'live')
            || ($intent['amount_received'] ?? null) !== $payment->amount_minor
            || strtoupper((string) ($intent['currency'] ?? '')) !== $payment->currency
            || data_get($intent, 'metadata.sefar_flow') !== 'quick_payment'
            || data_get($intent, 'metadata.quick_payment') !== $payment->uuid
            || ! is_array($charge)
            || ($charge['object'] ?? null) !== 'charge'
            || ($charge['payment_intent'] ?? null) !== $payment->payment_intent_id
            || ($charge['paid'] ?? null) !== true
            || ($charge['livemode'] ?? null) !== ($payment->stripe_mode === 'live')
            || ($charge['amount'] ?? null) !== $payment->amount_minor
            || strtoupper((string) ($charge['currency'] ?? '')) !== $payment->currency) {
            throw new RuntimeException('Los datos contables no corresponden al pago confirmado.');
        }

        $billing = is_array($charge['billing_details'] ?? null) ? $charge['billing_details'] : [];
        $accounting = data_get($payment->payment_details, 'stripe_accounting', []);
        $address = [];
        foreach (['line1', 'line2', 'city', 'state', 'postal_code', 'country'] as $field) {
            $address[$field] = $this->text(data_get($billing, "address.{$field}"))
                ?? $this->text(data_get($accounting, "address.{$field}"));
        }
        $customer = $intent['customer'] ?? null;
        $last4 = data_get($charge, 'payment_method_details.card.last4');
        $verified = [
            'customer_id' => is_string($customer) && preg_match('/^cus_[A-Za-z0-9]+$/D', $customer)
                ? $customer : $this->text($accounting['customer_id'] ?? null),
            'name' => $this->text($billing['name'] ?? null) ?? $this->text($accounting['name'] ?? null),
            'email' => $this->text($billing['email'] ?? null) ?? $this->text($accounting['email'] ?? null),
            'card_last4' => is_string($last4) && preg_match('/^\d{4}$/D', $last4) ? $last4 : null,
            'address' => $address,
            'retrieved_at' => now()->toIso8601String(),
        ];

        return DB::transaction(function () use ($payment, $verified): QuickPayment {
            $row = QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'paid' || $row->payment_intent_id !== $payment->payment_intent_id) {
                throw new RuntimeException('El pago cambió durante la consulta contable.');
            }
            $details = $row->payment_details ?? [];
            $details['stripe_accounting'] = $verified;
            $row->update(['payment_details' => $details]);

            return $row;
        });
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 500) : null;
    }
}
