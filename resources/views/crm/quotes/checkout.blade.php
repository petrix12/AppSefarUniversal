@extends(!empty($publicToken)?'crm.quotes.layouts.public':'adminlte::page')
@section('title','Pagar presupuesto')
@section('content_header')<h1>{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}</h1>@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/crm-quotes.css') }}"><link rel="stylesheet" href="{{ asset('css/crm-quote-workspace.css') }}">@stop
@section('content')
@php
    $money=fn($cents)=>number_format($cents/100,2,',','.').' '.$quote->currency;
    $pendingAmount=$pending?\App\Support\QuoteMoney::cents($pending->amount):null;
    $installment=$pending && $pendingAmount<$progress['balance_cents'];
    $paymentRoutes=!empty($publicToken)?'quotes.public.':'quotes.client.';
    $paymentParameter=!empty($publicToken)?$publicToken:$quote;
    $receiptParameters=!empty($publicToken)?['token'=>$publicToken]:['quote'=>$quote];
@endphp
<div class="quote-workspace">
@if(session('error'))<div class="alert alert-warning">{{ session('error') }}</div>@endif
<div class="qw-panel"><h2 class="h4">{{ $snapshot['title'] }}</h2><p class="text-muted">Preparado para <strong>{{ $snapshot['recipient'] }}</strong></p>
<div class="qw-stats qw-money-stats"><div class="qw-stat"><span>Presupuesto</span><strong>{{ $money($progress['total_cents']) }}</strong></div><div class="qw-stat"><span>Pagado</span><strong>{{ $money($progress['paid_cents']) }}</strong></div><div class="qw-stat"><span>Saldo pendiente</span><strong>{{ $money($progress['balance_cents']) }}</strong></div></div>
<div class="qw-payment-progress" role="progressbar" aria-label="Porcentaje pagado" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['total_cents']?round($progress['paid_cents']*100/$progress['total_cents']):0 }}"><span style="width:{{ $progress['total_cents']?min(100,$progress['paid_cents']*100/$progress['total_cents']):0 }}%"></span></div>
@if($quote->status==='paid')
<div class="alert alert-success">Pago confirmado. Gracias por confiar en Sefar Universal.</div>
@elseif($payable && $configured)
@if($progress['paid_cents']>0)<p>Su abono está confirmado. Puede pagar el saldo o continuar con otro abono.</p>@endif
<form id="quote-payment-form" data-intent-url="{{ route($paymentRoutes.'intent',$paymentParameter) }}" data-return-url="{{ route($paymentRoutes.'complete',$paymentParameter) }}" data-cancel-url="{{ route($paymentRoutes.'cancel-payment',$paymentParameter) }}" data-key="{{ config('services.stripe.key') }}" data-reference="{{ $pending?->uuid }}" data-currency="{{ $quote->currency }}">
@csrf<input type="hidden" name="payment_key" value="{{ $pending?->checkout_key ?: (string)\Illuminate\Support\Str::uuid() }}">
<div class="row">
<div class="col-md-6 mb-3"><label class="qw-amount-choice"><input type="radio" name="payment_option" value="full" @checked(!$installment) @disabled($pending)>Pagar {{ $progress['paid_cents']?'el saldo':'el total' }}<small>{{ $money($progress['balance_cents']) }}</small></label></div>
@if($progress['installment_allowed'] && $progress['balance_cents']>$progress['minimum_cents'])
<div class="col-md-6 mb-3"><label class="qw-amount-choice"><input type="radio" name="payment_option" value="installment" @checked($installment) @disabled($pending)>Realizar un abono<small>Desde {{ $money($progress['minimum_cents']) }} · @if(\App\Services\CrmQuoteSefardiOffer::applies($snapshot['content'] ?? []) && !$progress['paid_cents']) mínimo inicial del 30 % de los honorarios @else mínimo {{ $progress['total_cents']<600000?'50 % entre 2.000 y 5.999,99 EUR':'20 % desde 6.000 EUR' }} @endif</small></label></div>
@elseif(!$progress['installment_allowed'])
<p class="small text-muted">Las cotizaciones inferiores a 2.000 EUR se pagan en un solo pago.</p>
@endif
</div>
<div id="quote-installment-fields" class="form-group" @if(!$installment) hidden @endif><label for="quote-installment-amount">¿Cuánto desea abonar? ({{ $quote->currency }})</label><input class="form-control" style="max-width:320px" id="quote-installment-amount" type="number" name="installment_amount" min="{{ \App\Support\QuoteMoney::decimal($progress['minimum_cents']) }}" max="{{ \App\Support\QuoteMoney::decimal($progress['balance_cents']) }}" step="0.01" value="{{ $installment?$pending->amount:\App\Support\QuoteMoney::decimal($progress['minimum_cents']) }}" @readonly($pending)><small class="form-text text-muted">@if(\App\Services\CrmQuoteSefardiOffer::applies($snapshot['content'] ?? []) && !$progress['paid_cents']) El primer abono es de al menos el 30 % de los honorarios. @else El abono mínimo es {{ $progress['total_cents']<600000?'50':'20' }} % del total original. @endif El último puede ser el saldo restante. Cada pago genera su comprobante.</small></div>
<p class="small text-muted">Usted decide cuándo realizar cada pago. Los abonos no generan cargos automáticos en su tarjeta.</p>
<button type="button" class="btn btn-primary btn-lg" id="quote-pay-now">Pagar ahora</button>
<button type="button" class="btn btn-outline-secondary" id="quote-change-amount" @if(!$pending) hidden @endif>Cambiar importe</button>
@if($pending)<p class="small text-muted mt-2">Hay un pago preparado de {{ $money($pendingAmount) }}. Puede reanudarlo o cambiar su importe antes de pagar.</p>@endif
<div class="modal fade" id="quote-payment-modal" tabindex="-1" role="dialog" aria-labelledby="quote-payment-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title h5" id="quote-payment-title">Pagar {{ $quote->quote_number }}</h2><button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">&times;</button></div><div class="modal-body">
<p id="quote-payment-amount" class="h4"></p><div id="quote-payment-element"></div><p id="quote-payment-message" role="status" aria-live="polite" class="mt-3"></p><button class="btn btn-primary btn-block mt-3" id="quote-payment-submit" disabled>Confirmar pago</button>
<button type="button" class="btn btn-link mt-2" id="quote-payment-check">Comprobar mi pago</button>
</div></div></div></div>
</form>
@else<div class="alert alert-info">@if($quote->currency!=='EUR')Esta cotización conserva su moneda original. La app procesa pagos en EUR; solicite una nueva propuesta en euros. No se convertirá automáticamente.@elseif($quote->isExpired())El presupuesto venció. Solicite su actualización.@else Contacte con Atención al Representado para continuar con esta propuesta.@endif</div>@endif
</div>
@if($payments->isNotEmpty())
<div class="qw-panel"><h2 class="h5">Mis pagos y comprobantes</h2><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Pago</th><th>Fecha</th><th>Importe</th><th>Saldo después del pago</th><th></th></tr></thead><tbody>@foreach($payments as $payment)<tr><td>{{ $payment->payment_summary['number']??$loop->iteration }}</td><td>{{ $payment->paid_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</td><td>{{ number_format((float)$payment->amount,2,',','.') }} {{ $payment->currency }}</td><td>{{ $money($payment->payment_summary['balance_cents']??0) }}</td><td><a href="{{ route($paymentRoutes.'receipt',$receiptParameters+['payment'=>$payment->id]) }}" class="btn btn-sm btn-outline-primary">Descargar mi comprobante</a></td></tr>@endforeach</tbody></table></div></div>
@endif
<details class="qw-panel qw-details"><summary>Ver mi presupuesto</summary>@include('crm.quotes.partials.document-pages',['payUrl'=>null,'pdf'=>false])</details>
</div>
@stop
@section('js')@if($payable && $configured && $quote->status!=='paid')<script src="https://js.stripe.com/v3/"></script><script src="{{ asset('js/crm-quote-payment.js') }}?v={{ filemtime(public_path('js/crm-quote-payment.js')) }}"></script>@endif@stop
