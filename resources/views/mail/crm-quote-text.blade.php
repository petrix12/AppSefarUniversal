{{ $snapshot['title'] }}
{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}

@if($followup)
Respetado/a {{ $snapshot['recipient'] }},

Hace unos días le enviamos su presupuesto de {{ $snapshot['service_name'] }}. ¿Ha podido revisarlo? Queremos saber si desea continuar o necesita aclarar alguna duda.
@else
{!! app(\App\Services\CrmQuoteTemplates::class)->personalize($snapshot['content']['email_body'], $snapshot) !!}
@endif

Importe: {{ number_format((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}
Puede pagar el total o realizar abonos desde el 20 % del presupuesto.

Pagar ahora: {{ $payUrl }}
Ver mi presupuesto y responder: {{ $url }}

Su presupuesto personalizado está adjunto en PDF.
Atención al Representado: {{ config('app.client_access_support_email','info@sefaruniversal.com') }} · +34 911 980 993

Indicar interés, hacer una consulta o detener los recordatorios: {{ $url }}#responder
