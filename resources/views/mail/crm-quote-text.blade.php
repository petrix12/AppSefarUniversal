{{ $snapshot['title'] }}
{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}

@if($followup)
Respetado/a {{ $snapshot['recipient'] }},

Hace unos días le enviamos su presupuesto de {{ $snapshot['service_name'] }}. ¿Ha podido revisarlo? Queremos saber si desea continuar o necesita aclarar alguna duda.
@else
{!! app(\App\Services\CrmQuoteTemplates::class)->personalize($snapshot['content']['email_body'], $snapshot) !!}
@endif

Importe: {{ format_money((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}
@if(\App\Services\CrmQuoteSefardiOffer::applies($snapshot['content'] ?? []))
Puede pagar el total o realizar un primer abono desde {{ format_money(\App\Services\CrmQuoteSefardiOffer::minimumForSnapshot($snapshot)/100,2,',','.') }} {{ $snapshot['currency'] }}.
@else
Puede pagar el total o realizar abonos desde el 20 % del presupuesto.
@endif

Pagar ahora: {{ $payUrl }}
Ver mi presupuesto y responder: {{ $url }}

Su presupuesto personalizado está adjunto en PDF.
Atención al Representado: {{ config('app.client_access_support_email','info@sefaruniversal.com') }} · +34 911 980 993

Indicar interés o hacer una consulta: {{ $url }}#responder
@if(!empty($unsubscribeUrl))Dejar de recibir estos correos: {{ $unsubscribeUrl }}@endif
