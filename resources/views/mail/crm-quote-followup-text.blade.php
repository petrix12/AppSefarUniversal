{{ $snapshot['service_name'] }} · {{ $snapshot['number'] }}

{{ $followupBody }}

Revisar presupuesto: {{ $url }}
Pagar ahora: {{ $payUrl }}

Sefar Universal · Atención al Representado
{{ config('app.client_access_support_email','info@sefaruniversal.com') }}
@if(!empty($unsubscribeUrl))
Dejar de recibir estos correos: {{ $unsubscribeUrl }}
@endif
