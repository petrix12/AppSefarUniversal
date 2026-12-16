{{ $snapshot['title'] }}
{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}
@php
    $paymentTerms = app(\App\Services\CrmQuotePaymentPolicy::class)->forSnapshot($snapshot);
    $minimumLabel = number_format($paymentTerms['minimum_cents'] / 100, 2, ',', '.').' '.$snapshot['currency'];
@endphp

@if($followup)
Respetado/a {{ $snapshot['recipient'] }},

Hace unos días le enviamos su presupuesto de {{ $snapshot['service_name'] }}. ¿Ha podido revisarlo? Queremos saber si desea continuar o necesita aclarar alguna duda.
@else
{!! app(\App\Services\CrmQuoteTemplates::class)->personalize($snapshot['content']['email_body'], $snapshot) !!}
@endif

Importe: {{ number_format((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}
@if($paymentTerms['installment_allowed'])Puede pagar el total o realizar un abono mínimo del {{ $paymentTerms['initial_percent'] }} % ({{ $minimumLabel }}).
@else Pago completo (100 %): {{ number_format((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}.
@endif

Pagar ahora: {{ $payUrl }}
Ver mi presupuesto y responder: {{ $url }}

Su presupuesto personalizado está adjunto en PDF.
Atención al Representado: {{ config('app.client_access_support_email','info@sefaruniversal.com') }} · +34 911 980 993

Indicar interés, hacer una consulta o detener los recordatorios: {{ $url }}#responder
