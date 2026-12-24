@if($payment->stripe_mode !== 'live')<p><strong>PRUEBA: no se ha realizado un cobro real. No conciliar este registro.</strong></p>@endif
<p>Se confirmó un pago de Banca Online 2026.</p>
@if($payment->factura_id)
<p><strong>Registrado en el COS.</strong> Comprobante: {{ $payment->factura_id }}.</p>
@else
<p><strong>Requiere revisión de Administración para completar el registro en el COS.</strong></p>
@endif
@if(data_get($payment->payment_details, 'beneficiary_name'))
<p><strong>Beneficiario indicado:</strong> {{ data_get($payment->payment_details, 'beneficiary_name') }}<br>
<strong>Correo del beneficiario:</strong> {{ data_get($payment->payment_details, 'beneficiary_email') }}<br>
<strong>Servicio:</strong> {{ data_get($payment->payment_details, 'service_label') }}<br>
<strong>Tipo de pago:</strong> {{ ['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono o cuota'][data_get($payment->payment_details, 'payment_kind')] ?? 'Sin indicar' }}<br>
<strong>Cotización o referencia:</strong> {{ data_get($payment->payment_details, 'quote_reference') ?: 'Sin indicar' }}</p>
@endif
<p><strong>Nombre indicado:</strong> {{ $payment->payer_name }}<br><strong>Correo:</strong> {{ $payment->payer_email }}<br><strong>Concepto indicado:</strong> {{ $payment->payment_concept ?: 'Pendiente de confirmar por Administración' }}<br><strong>Importe:</strong> {{ \App\Services\StripeMoney::display($payment->amount_minor,$payment->currency) }}<br><strong>Referencia:</strong> {{ $payment->uuid }}<br><strong>Referencia Stripe:</strong> {{ $payment->payment_intent_id }}<br><strong>Fecha:</strong> {{ $payment->paid_at?->timezone('America/Caracas')->format('d/m/Y H:i') }}</p>
<p><a href="{{ route('quick-payments.admin.index') }}">Revisar y vincular con un representado del COS</a></p>
<p>El nombre y el correo fueron indicados por quien realizó el pago. Administración revisará el concepto y el representado al conciliar; entonces se emitirá la factura en el COS.</p>
