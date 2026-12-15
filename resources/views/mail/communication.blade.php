@component('mail.layouts.base', ['title'=>$communication->subject, 'badge'=>'SEFAR UNIVERSAL'])
    <h1 style="font-size:24px;line-height:1.3;margin:0 0 22px;">{{ $communication->subject }}</h1>
    @foreach(preg_split('/\R\s*\R/u', trim($communication->body)) as $paragraph)
        <p style="margin:0 0 16px;">{!! nl2br(e($paragraph)) !!}</p>
    @endforeach
    @if($communication->quote && $communication->kind==='ai_reply')
        @php
            $sent = $communication->quote->latestSentDelivery;
        @endphp
        @if($sent)
            <p style="margin:24px 0;"><a class="sefar-email-action" href="{{ route('quotes.public.show',$sent->token) }}" style="display:inline-block;padding:14px 24px;background:#093143;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold;">Ver mi presupuesto</a></p>
        @endif
    @endif
    @if($communication->quote && $communication->kind==='balance_reminder' && $communication->quote->latestSentDelivery)
        <p style="margin:24px 0;"><a class="sefar-email-action" href="{{ route('quotes.public.pay',$communication->quote->latestSentDelivery->token) }}" style="display:inline-block;padding:14px 24px;background:#093143;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold;">Consultar y pagar mi saldo</a></p>
    @endif
@endcomponent
