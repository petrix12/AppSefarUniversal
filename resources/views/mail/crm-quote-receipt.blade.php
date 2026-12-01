@component('mail.layouts.base', ['title'=>'Su pago está confirmado', 'eyebrow'=>'Sefar Universal · Comprobante de pago'])
    <p>Respetado/a {{ $order->snapshot['recipient']??$order->user?->name }},</p>
    <p>Hemos recibido el pago de <strong>{{ number_format((float)$order->amount,2,',','.') }} {{ $order->currency }}</strong> correspondiente a su presupuesto <strong>{{ $order->quote->quote_number }}</strong> de {{ $order->snapshot['service_name'] }}.</p>
    <p>Adjuntamos su comprobante. También puede consultarlo en la app.</p>
    @php($currentBalance=$order->quote->balanceCents())
    @if($currentBalance>0)<p>Su abono está confirmado. <strong>Saldo pendiente: {{ number_format($currentBalance/100,2,',','.') }} {{ $order->currency }}</strong>. Puede consultar sus pagos y realizar otro abono desde la app.</p>@endif
    @php($sentDelivery=$order->quote->latestSentDelivery)
    @include('mail.partials.action',['url'=>$sentDelivery?route('quotes.public.pay',$sentDelivery->token):route('quotes.client.show',$order->quote),'label'=>'Ver mi comprobante'])
    <p>Si tiene alguna duda, contacte con Atención al Representado: <a href="mailto:{{ config('app.client_access_support_email', 'info@sefaruniversal.com') }}">{{ config('app.client_access_support_email', 'info@sefaruniversal.com') }}</a>.</p>
@endcomponent
