<?php

namespace App\Support;

use Illuminate\Http\Request;

final class BankPaymentInput
{
    private const FIELDS = ['_token', 'cf-turnstile-response', 'registration_website', 'website',
        'request_key', 'payer_name', 'payer_email', 'payer_document', 'payment_concept', 'amount', 'form_version', 'checkout_ui',
        'beneficiary_type', 'beneficiary_name', 'beneficiary_email', 'beneficiary_passport', 'beneficiaries',
        'service_label', 'payment_kind', 'quote_reference', 'process_phase', 'payment_method', 'currency',
        'transfer_paid_on', 'transfer_bank', 'transfer_reference', 'transfer_notes'];

    public static function sanitize(Request $request)
    {
        $card = false;
        $input = $request->all();
        array_walk_recursive($input, function ($value, $key) use (&$card): void {
            if (in_array(strtolower((string) $key), ['card_number', 'cardnumber', 'number', 'cvc', 'cvv', 'pan', 'expiry', 'exp_month', 'exp_year'], true)) $card = true;
        });
        if ($card || $request->hasAny(['card', 'payment_method_data'])) {
            return response()->json(['message' => 'Introduce los datos de tarjeta únicamente en el formulario seguro de Stripe.'], 422)
                ->header('Cache-Control', 'private, no-store');
        }
        $request->replace($request->only(self::FIELDS));
        $request->files->replace(array_intersect_key($request->files->all(), ['transfer_receipt' => true]));
        return null;
    }
}
