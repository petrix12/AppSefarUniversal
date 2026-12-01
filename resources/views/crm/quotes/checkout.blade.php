@extends('adminlte::page')
@section('title','Pagar presupuesto')
@section('content_header')<h1>{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}</h1>@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/crm-quotes.css') }}">@stop
@section('content')
@if(session('error'))<div class="alert alert-warning">{{ session('error') }}</div>@endif
<div class="card"><div class="card-body"><h2 class="h4">{{ $snapshot['title'] }}</h2><p class="h3">{{ number_format((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}</p>
@if($quote->status==='paid')
<div class="alert alert-success">Pago confirmado. Gracias por confiar en Sefar Universal.</div><a class="btn btn-primary" href="{{ route('quotes.client.receipt',$quote) }}">Descargar mi comprobante</a>
@elseif($payable && $configured)
<p>El pago corresponde al importe y servicio de este presupuesto.</p>
<button type="button" class="btn btn-primary btn-lg" id="quote-pay-now">Pagar ahora</button>
<div class="modal fade" id="quote-payment-modal" tabindex="-1" role="dialog" aria-labelledby="quote-payment-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title h5" id="quote-payment-title">Pagar {{ $quote->quote_number }}</h2><button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">&times;</button></div><div class="modal-body">
<form id="quote-payment-form" data-intent-url="{{ route('quotes.client.intent',$quote) }}" data-return-url="{{ route('quotes.client.complete',$quote) }}" data-key="{{ config('services.stripe.key') }}">@csrf
<div id="quote-payment-element"></div><p id="quote-payment-message" role="status" aria-live="polite" class="mt-3"></p><button class="btn btn-primary btn-block mt-3" id="quote-payment-submit" disabled>Confirmar pago · {{ number_format((float)$quote->total,2,',','.') }} {{ $quote->currency }}</button></form>
<button type="button" class="btn btn-link mt-2" id="quote-payment-check">Comprobar mi pago</button></div></div></div></div>
@else<div class="alert alert-info">{{ $quote->isExpired()?'El presupuesto venció. Solicite su actualización.':'Contacte con Atención al Representado para continuar con esta propuesta.' }}</div>@endif
</div></div>
<details class="card"><summary class="card-header">Ver mi presupuesto</summary><div class="card-body">@include('crm.quotes.partials.document-pages',['payUrl'=>null,'pdf'=>false])</div></details>
@stop
@section('js')@if($payable && $configured && $quote->status!=='paid')<script src="https://js.stripe.com/v3/"></script><script src="{{ asset('js/crm-quote-payment.js') }}"></script>@endif@stop
