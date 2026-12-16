{{ $snapshot['title'] }}
{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}
@php
    $paymentTerms = app(\App\Services\CrmQuotePaymentPolicy::class)->forSnapshot($snapshot);
    $minimumLabel = format_money($paymentTerms['minimum_cents'] / 100, 2, ',', '.').' '.$snapshot['currency'];
@endphp

@if($followup)
Respetado/a {{ $snapshot['recipient'] }},

Hace unos días le enviamos su presupuesto de {{ $snapshot['service_name'] }}. ¿Ha podido revisarlo? Queremos saber si desea continuar o necesita aclarar alguna duda.
@else
{!! app(\App\Services\CrmQuoteTemplates::class)->personalize($snapshot['content']['email_body'], $snapshot) !!}
@endif

Importe: {{ format_money((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}
@if($paymentTerms['offer_minimum_applied'])Puede pagar el total o realizar un primer abono desde {{ $minimumLabel }} (mínimo inicial del 30 % de los honorarios).
@elseif($paymentTerms['installment_allowed'])Puede pagar el total o realizar un abono mínimo del {{ $paymentTerms['initial_percent'] }} % ({{ $minimumLabel }}).
@else Pago completo (100 %): {{ format_money((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}.
@endif

Pagar ahora: {{ $payUrl }}
Ver mi presupuesto y responder: {{ $url }}

Su presupuesto personalizado está adjunto en PDF.
Atención al Representado: {{ config('app.client_access_support_email','info@sefaruniversal.com') }} · +34 911 980 993

Indicar interés o hacer una consulta: {{ $url }}#responder
@if(!empty($unsubscribeUrl))Dejar de recibir estos correos: {{ $unsubscribeUrl }}@endif
