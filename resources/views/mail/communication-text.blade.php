{{ $communication->subject }}

{{ $communication->body }}

@if($communication->quote && $communication->kind==='balance_reminder' && $communication->quote->latestSentDelivery)
Consultar y pagar mi saldo: {{ route('quotes.public.pay',$communication->quote->latestSentDelivery->token) }}
@endif

Sefar Universal · Atención al Representado
{{ config('app.client_access_support_email','info@sefaruniversal.com') }}
