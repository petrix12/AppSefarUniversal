@php
    $details = $payment->payment_details ?? [];
    $transfer = data_get($details, 'bank_transfer', []);
    $people = data_get($details, 'beneficiary_type') === 'group'
        ? data_get($details, 'beneficiaries', [])
        : [[
            'name' => data_get($details, 'beneficiary_name'),
            'email' => data_get($details, 'beneficiary_email'),
            'passport' => data_get($details, 'beneficiary_passport'),
            'amount_minor' => $payment->amount_minor,
            'process_phase' => data_get($details, 'process_phase'),
        ]];
@endphp
@component('mail.layouts.base', ['title' => 'Transferencia declarada · Pendiente de verificar'])
    <h1>Transferencia declarada</h1>
    <p><strong>Pendiente de verificación por Contabilidad.</strong> La declaración y el recibo adjunto no confirman que el dinero haya sido recibido. No se ha generado un comprobante en el COS.</p>
    <h2 style="font-size:18px;">Datos del depositante</h2>
    <p>
        <strong>Nombre y apellidos:</strong> {{ $payment->payer_name }}<br>
        <strong>Pasaporte o documento:</strong> {{ data_get($details, 'payer_document') }}<br>
        <strong>Correo:</strong> {{ $payment->payer_email }}
    </p>
    <h2 style="font-size:18px;">Datos de la transferencia</h2>
    <p>
        <strong>Fecha de pago indicada:</strong> {{ data_get($transfer, 'paid_on') }}<br>
        <strong>Banco:</strong> {{ data_get($transfer, 'bank') }}<br>
        <strong>Divisa:</strong> {{ $payment->currency }}<br>
        <strong>Monto total declarado:</strong> {{ \App\Services\StripeMoney::display($payment->amount_minor, $payment->currency) }}<br>
        <strong>Número de recibo / referencia bancaria:</strong> {{ data_get($transfer, 'reference') }}<br>
        <strong>Servicio por el que paga:</strong> {{ data_get($details, 'service_label') }}<br>
        <strong>Concepto:</strong> {{ $payment->payment_concept }}<br>
        <strong>Tipo de pago:</strong> {{ ['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono o cuota'][data_get($details, 'payment_kind', '')] ?? 'No indicado' }}<br>
        <strong>Cotización o referencia:</strong> {{ data_get($details, 'quote_reference') ?: 'No indicada' }}
    </p>
    <h2 style="font-size:18px;">Personas por las que se paga</h2>
    <table width="100%" cellpadding="8" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;table-layout:fixed;">
        <thead><tr>
            <th scope="col" style="border:1px solid #d6e2e8;text-align:left;">Nombres y apellidos</th>
            <th scope="col" style="border:1px solid #d6e2e8;text-align:left;">Pasaporte o documento</th>
            <th scope="col" style="border:1px solid #d6e2e8;text-align:right;">Monto (EUR)</th>
            <th scope="col" style="border:1px solid #d6e2e8;text-align:left;">Fase del proceso</th>
        </tr></thead>
        <tbody>
            @foreach($people as $person)
                <tr>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;">{{ data_get($person, 'name') }}<br><span style="font-size:12px;">{{ data_get($person, 'email') }}</span></td>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;">{{ data_get($person, 'passport') }}</td>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;text-align:right;">{{ \App\Services\StripeMoney::display((int) data_get($person, 'amount_minor'), $payment->currency) }}</td>
                    <td style="border:1px solid #d6e2e8;vertical-align:top;">{{ data_get($person, 'process_phase') ?: 'N/A' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if(data_get($transfer, 'notes'))
        <h2 style="font-size:18px;margin-top:24px;">Información adicional del pago</h2>
        <p style="white-space:pre-line;">{{ data_get($transfer, 'notes') }}</p>
    @endif
    <p style="margin-top:24px;"><strong>Referencia de la declaración:</strong> {{ $payment->uuid }}<br>
        <strong>Fecha de declaración:</strong> {{ $payment->created_at?->timezone('America/Caracas')->format('d/m/Y H:i') }}</p>
    <p><a href="{{ route('quick-payments.admin.transfer-receipt', $payment) }}">Descargar el recibo adjunto (acceso autorizado)</a></p>
    <p><a href="{{ route('quick-payments.admin.index', ['payment_method' => 'bank_transfer']) }}">Revisar transferencias declaradas en Banca Online</a></p>
@endcomponent
