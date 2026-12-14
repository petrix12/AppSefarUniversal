@if($payment->stripe_mode !== 'live')<p><strong>PRUEBA: no se ha realizado un cobro real. No conciliar este registro.</strong></p>@endif
<p>Se confirmó un pago rápido pendiente de conciliación.</p>
<p><strong>Nombre indicado:</strong> {{ $payment->payer_name }}<br><strong>Correo:</strong> {{ $payment->payer_email }}<br><strong>Importe:</strong> {{ \App\Services\StripeMoney::display($payment->amount_minor,$payment->currency) }}<br><strong>Referencia:</strong> {{ $payment->uuid }}<br><strong>Referencia Stripe:</strong> {{ $payment->payment_intent_id }}<br><strong>Fecha:</strong> {{ $payment->paid_at?->timezone('America/Caracas')->format('d/m/Y H:i') }}</p>
<p><a href="{{ route('quick-payments.admin.index') }}">Revisar y vincular con un representado del COS</a></p>
<p>El nombre y el correo fueron indicados por quien realizó el pago. La vinculación y su aplicación contable requieren revisión de Administración.</p>
