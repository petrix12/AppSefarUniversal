{{ $communication->subject }}

{{ $communication->body }}

@if($communication->quote && $communication->kind==='balance_reminder' && $communication->quote->latestSentDelivery)
Consultar y pagar mi saldo: {{ route('quotes.public.pay',$communication->quote->latestSentDelivery->token) }}
@endif

Sefar Universal · Atención al Representado
{{ config('app.client_access_support_email','info@sefaruniversal.com') }}
@php
    $preferenceDelivery=in_array($communication->kind,['manual','ai_reply','balance_reminder'],true)
        ? ($communication->quoteDelivery ?: $communication->quote?->latestSentDelivery) : null;
    $canShowPreference=$preferenceDelivery && in_array(mb_strtolower(trim($preferenceDelivery->recipient_email)),
        array_map(fn ($address)=>mb_strtolower(trim($address)),$communication->recipients ?? []),true);
@endphp
@if($canShowPreference)
Dejar de recibir estos correos: {{ route('quotes.public.unsubscribe.show',$preferenceDelivery->token) }}
@endif
