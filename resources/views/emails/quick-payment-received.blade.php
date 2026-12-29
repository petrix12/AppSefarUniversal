@php
    $details = $payment->payment_details ?? [];
    $accounting = data_get($details, 'stripe_accounting', []);
    $people = data_get($details, 'beneficiary_type') === 'group'
        ? data_get($details, 'beneficiaries', [])
        : (data_get($details, 'beneficiary_name') ? [[
            'name' => data_get($details, 'beneficiary_name'),
            'email' => data_get($details, 'beneficiary_email'),
            'passport' => data_get($details, 'beneficiary_passport'),
            'amount_minor' => $payment->amount_minor,
            'process_phase' => data_get($details, 'process_phase'),
        ]] : []);
    $payerDocument = data_get($details, 'payer_document')
        ?: (data_get($details, 'beneficiary_type') === 'self' ? data_get($details, 'beneficiary_passport') : null);
    $amount = \App\Services\StripeMoney::display($payment->amount_minor, $payment->currency);
    $paymentKind = ['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono o cuota'][data_get($details, 'payment_kind', '')] ?? 'No registrado';
    $labelStyle = 'width:38%;padding:9px 10px;border-bottom:1px solid #e0e8ed;text-align:left;vertical-align:top;font-weight:700;';
    $valueStyle = 'padding:9px 10px;border-bottom:1px solid #e0e8ed;vertical-align:top;word-break:break-word;';
@endphp
@component('mail.layouts.base', ['title' => 'Pago en euros · Stripe', 'preheader' => 'Pago confirmado: '.$amount])
    @if($payment->stripe_mode !== 'live')
        <p><strong>PRUEBA: no se ha realizado un cobro real. No conciliar este registro.</strong></p>
    @endif
    <h1 style="font-size:24px;">Pago en euros · Stripe</h1>
    <p>Se confirmó un pago de Banca Online 2026.</p>

    <h2 style="font-size:18px;">Datos de quien realiza el pago</h2>
    <table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:24px;table-layout:fixed;">
        @foreach([
            'Nombre del pagador' => $payment->payer_name,
            'Documento de identidad del pagador' => $payerDocument ?: 'No registrado',
            'Correo del pagador' => $payment->payer_email,
            'Forma de pago' => 'STRIPE (TARJETA)',
            'Concepto indicado' => $payment->payment_concept ?: 'Pendiente de confirmar por Administración',
            'Servicio' => data_get($details, 'service_label') ?: 'No registrado',
            'Tipo de pago' => $paymentKind,
            'Cotización o referencia' => data_get($details, 'quote_reference') ?: 'No registrada',
        ] as $label => $value)
            <tr><th scope="row" style="{{ $labelStyle }}">{{ $label }}</th><td style="{{ $valueStyle }}">{{ $value }}</td></tr>
        @endforeach
    </table>

    <h2 style="font-size:18px;">Personas por las que se paga</h2>
    <table width="100%" cellpadding="8" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;table-layout:fixed;margin-bottom:24px;">
        <thead>
            <tr style="background:#e8f2f5;">
                <th scope="col" style="width:34%;border:1px solid #d6e2e8;text-align:left;">Nombres y apellidos</th>
                <th scope="col" style="width:22%;border:1px solid #d6e2e8;text-align:left;font-size:12px;">Pasaporte o documento</th>
                <th scope="col" style="width:22%;border:1px solid #d6e2e8;text-align:right;">Monto ({{ $payment->currency }})</th>
                <th scope="col" style="width:22%;border:1px solid #d6e2e8;text-align:left;">Fase del proceso</th>
            </tr>
        </thead>
        <tbody>
            @forelse($people as $person)
                <tr>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;">{{ data_get($person, 'name') }}@if(data_get($person, 'email'))<br><span style="font-size:12px;">{{ data_get($person, 'email') }}</span>@endif</td>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;">{{ data_get($person, 'passport') ?: 'No registrado' }}</td>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;text-align:right;">{{ \App\Services\StripeMoney::display((int) data_get($person, 'amount_minor', 0), $payment->currency) }}</td>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;">{{ data_get($person, 'process_phase') ?: 'N/A' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" style="border:1px solid #d6e2e8;">Beneficiarios no registrados. Administración debe revisar este pago.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2 style="font-size:18px;">Información del cobro</h2>
    <table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:24px;table-layout:fixed;">
        @foreach([
            'Descripción' => $payment->receiptConcept() ?: 'Pago a Sefar Universal',
            'Importe total' => $amount,
            'Moneda' => $payment->currency,
            'ID de transacción Stripe' => $payment->payment_intent_id ?: 'No registrado',
            'ID de cliente Stripe' => data_get($accounting, 'customer_id') ?: 'No registrado',
            'Referencia del pago' => $payment->uuid,
            'Fecha del pago' => $payment->paid_at ? $payment->paid_at->timezone('America/Caracas')->format('d/m/Y H:i').' (Caracas)' : 'No registrada',
        ] as $label => $value)
            <tr><th scope="row" style="{{ $labelStyle }}">{{ $label }}</th><td style="{{ $valueStyle }}">{{ $value }}</td></tr>
        @endforeach
    </table>

    <h2 style="font-size:18px;">Información del titular de la tarjeta</h2>
    <table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:24px;table-layout:fixed;">
        @foreach([
            'Nombre y apellidos del titular' => data_get($accounting, 'name') ?: 'No registrado en Stripe',
            'Correo registrado en Stripe' => data_get($accounting, 'email') ?: 'No registrado en Stripe',
            'Últimos 4 dígitos de la tarjeta' => data_get($accounting, 'card_last4') ?: 'No disponibles en Stripe',
        ] as $label => $value)
            <tr><th scope="row" style="{{ $labelStyle }}">{{ $label }}</th><td style="{{ $valueStyle }}">{{ $value }}</td></tr>
        @endforeach
    </table>

    <h2 style="font-size:18px;">Dirección de facturación</h2>
    <table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:24px;table-layout:fixed;">
        @foreach(['line1' => 'Calle (línea 1)', 'line2' => 'Calle (línea 2)', 'city' => 'Ciudad', 'state' => 'Estado / Provincia', 'postal_code' => 'Código postal', 'country' => 'País'] as $field => $label)
            <tr><th scope="row" style="{{ $labelStyle }}">{{ $label }}</th><td style="{{ $valueStyle }}">{{ data_get($accounting, 'address.'.$field) ?: 'No registrado en Stripe' }}</td></tr>
        @endforeach
    </table>

    @if(data_get($details, 'beneficiary_type') === 'group' && \Illuminate\Support\Facades\Schema::hasTable('quick_payment_allocations'))
        <p><strong>Pago repartido por beneficiario:</strong></p>
        <ul>
            @foreach($payment->allocations as $allocation)
                <li>{{ data_get($allocation->beneficiary_details, 'name') }} · {{ data_get($allocation->beneficiary_details, 'email') }} · {{ \App\Services\StripeMoney::display($allocation->amount_minor, $payment->currency) }}:
                    {{ $allocation->factura_id ? 'Comprobante '.$allocation->factura_id : 'Pendiente de revisión' }}</li>
            @endforeach
        </ul>
    @elseif($payment->factura_id)
        <p><strong>Registrado en el COS.</strong> Comprobante: {{ $payment->factura_id }}.</p>
    @else
        <p><strong>Requiere revisión de Administración para completar el registro en el COS.</strong></p>
    @endif
    <p><a href="{{ route('quick-payments.admin.index') }}">Revisar y vincular con un representado del COS</a></p>
    <p style="font-size:13px;">Los datos del pagador, beneficiarios y fase fueron indicados en el formulario. Los datos del titular y de facturación corresponden a Stripe. Administración revisará las asignaciones que no identifiquen inequívocamente a un representado antes de emitir su comprobante.</p>
@endcomponent
