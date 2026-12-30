@extends('crm.quotes.layouts.public')
@section('title', 'Estado del pago')
@section('public_brand_title', 'Banca Online 2026')
@section('css')<style>.quick-payment-shell{max-width:520px;margin-inline:auto}</style>@stop
@section('content')
<div class="quick-payment-shell sefar-card">
    @if($payment->isBankTransfer())
        <h1>Transferencia declarada</h1>
        <div class="alert alert-info" role="status">Gracias, {{ $payment->payer_name }}. Recibimos tu declaración y el recibo adjunto. Contabilidad verificará la recepción de la transferencia.</div>
        <p>La declaración está pendiente de verificación y todavía no es una confirmación de pago.</p>
    @elseif($payment->status === 'paid')
        @if($payment->stripe_mode !== 'live')<div class="alert alert-warning" role="status">Modo de prueba · No hay cobro real.</div>@endif
        <h1>Pago confirmado</h1><div class="alert alert-success" role="status">Gracias, {{ $payment->payer_name }}. Stripe confirmó tu pago.</div>
    @elseif($payment->status === 'expired')
        <h1>Intento vencido</h1><p class="text-muted">Este intento venció sin confirmar un cobro.</p>
    @else
        <h1>Pago pendiente</h1><p class="text-muted">Usa «Comprobar estado» para consultar la confirmación.</p>
    @endif
    @if($payment->payment_concept)<p><strong>Concepto:</strong> {{ $payment->payment_concept }}</p>@endif
    <dl class="row mb-3"><dt class="col-sm-6">Importe</dt><dd class="col-sm-6">{{ format_money($payment->amount_minor / 100, 2, ',', '.') }} {{ $payment->currency }}</dd>
        <dt class="col-sm-6">Referencia</dt><dd class="col-sm-6 text-break">{{ $payment->uuid }}</dd>
        @if($payment->status === 'paid' && $payment->paid_at)<dt class="col-sm-6">Confirmación</dt><dd class="col-sm-6">{{ $payment->paid_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</dd>@endif
    </dl>
    @if($payment->isBankTransfer())
        <p class="text-muted">Fecha de transferencia indicada: {{ data_get($payment->payment_details, 'bank_transfer.paid_on') }}</p>
        <a class="btn btn-outline-primary btn-block" href="{{ route('quick-payments.create') }}">Volver a Banca Online</a>
    @elseif($payment->status !== 'paid')
        <a class="btn btn-outline-primary btn-block" href="{{ route('quick-payments.status', $token) }}">Comprobar estado</a>
        @if($payment->status === 'pending' && $payment->checkout_url)<a class="btn btn-primary btn-block" href="{{ $payment->checkout_url }}">Reanudar este pago en Stripe</a>@endif
        @if($payment->status === 'pending' && $payment->checkout_ui === 'elements')<a class="btn btn-primary btn-block" href="{{ route('quick-payments.create') }}#pago={{ $token }}">Reanudar el pago seguro</a>@endif
        @if($payment->status === 'expired')<a class="btn btn-primary btn-block" href="{{ route('quick-payments.create') }}">Nuevo pago</a>@endif
    @endif
</div>
@stop
