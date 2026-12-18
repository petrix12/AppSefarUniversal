@php
    $heroSrc = isset($message) ? $message->embed($hero['path']) : 'data:'.mime_content_type($hero['path']).';base64,'.base64_encode(file_get_contents($hero['path']));
    $logoSrc = isset($message) ? $message->embed($logoPath) : 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath));
    $sefardiOffer = \App\Services\CrmQuoteSefardiOffer::applies($snapshot['content'] ?? []);
    $sefardiDesign = \App\Services\CrmQuoteSefardiOffer::usesDesign($snapshot['content'] ?? []);
    $totalLabel = format_money((float)$snapshot['total'], 2, ',', '.').' '.$snapshot['currency'];
    $paymentTerms = app(\App\Services\CrmQuotePaymentPolicy::class)->forSnapshot($snapshot);
    $minimumLabel = format_money($paymentTerms['minimum_cents'] / 100, 2, ',', '.').' '.$snapshot['currency'];
@endphp
@component('mail.layouts.base', ['title'=>$snapshot['title'], 'preheader'=>'Su propuesta de '.$snapshot['service_name'].' está disponible.', 'contentRows'=>true, 'logoUrl'=>$logoSrc, 'logoWidth'=>80, 'badge'=>$followup?'SEGUIMIENTO DE SU PROPUESTA':'PRESUPUESTO PERSONALIZADO'])
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;">
    <tr><td style="padding:0;font-size:0;line-height:0;">
        <img class="sefar-quote-hero" src="{{ $heroSrc }}" alt="{{ $hero['alt'] }}" width="640" style="display:block;width:100%;max-width:640px;height:auto;border:0;">
    </td></tr>
    <tr><td class="sefar-email-header" style="padding:30px 32px 24px;border-bottom:1px solid {{ $theme['primary-soft'] }};">
        <p style="margin:0 0 10px;font-size:11px;line-height:1.4;letter-spacing:1.5px;font-weight:800;text-transform:uppercase;color:{{ $theme['accent'] }};">SEFAR UNIVERSAL · DERECHO GENEALOGISTA</p>
        <h1 style="margin:0 0 12px;font-size:29px;line-height:1.18;font-weight:800;color:{{ $theme['primary'] }};">{{ $followup?'Su siguiente paso sigue disponible':$snapshot['title'] }}</h1>
        @if($sefardiDesign && !$followup && !empty($snapshot['content']['subtitle']))<p style="margin:0 0 12px;font-size:17px;line-height:1.5;font-weight:700;color:{{ $theme['accent'] }};">{{ $snapshot['content']['subtitle'] }}</p>@endif
        <p style="margin:0;font-size:13px;line-height:1.6;color:{{ $theme['muted'] }};"><strong>{{ $snapshot['number'] }}</strong> · {{ $snapshot['service_name'] }}@if($snapshot['valid_until'])<br>Válido hasta el {{ \Carbon\Carbon::parse($snapshot['valid_until'])->format('d/m/Y') }}@endif</p>
    </td></tr>
    <tr><td class="sefar-email-header" style="padding:28px 32px 8px;font-size:16px;line-height:1.75;">
        @foreach($blocks as $block)
            @if($block['type']==='capture'){{ $block['html'] }}
            @elseif($block['type']==='phase' || $block['type']==='heading')
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;margin:12px 0 20px;border-collapse:collapse;"><tr><td style="padding:17px 20px;border-left:4px solid {{ $theme['accent'] }};background:{{ $theme['primary-soft'] }};">
                    <h2 style="margin:0;font-size:20px;line-height:1.4;color:{{ $theme['primary'] }};font-weight:800;">{{ $block['html'] }}</h2>
                </td></tr></table>
            @elseif($block['type']==='list')
                <ul style="margin:4px 0 24px;padding-left:23px;">@foreach($block['items'] as $item)<li style="padding:0 0 12px 4px;line-height:1.7;">{{ $item }}</li>@endforeach</ul>
            @elseif($block['type']==='question')
                <p style="margin:0 0 24px;padding:18px 20px;border-left:3px solid {{ $theme['accent-light'] }};background:{{ $theme['page'] }};font-size:18px;line-height:1.65;font-weight:700;color:{{ $theme['primary'] }};">{{ $block['html'] }}</p>
            @elseif($block['type']==='authority')
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;margin:6px 0 24px;border-collapse:collapse;"><tr><td style="padding:20px;border:1px solid {{ $theme['accent-light'] }};border-radius:8px;">
                    <p style="margin:0;font-size:15px;line-height:1.8;font-weight:700;">{{ $block['html'] }}</p>
                </td></tr></table>
            @else
                <p style="margin:0 0 20px;line-height:1.75;@if(in_array($block['type'],['greeting','signature'],true))font-weight:700;@endif">{{ $block['html'] }}</p>
            @endif
        @endforeach
    </td></tr>
    <tr><td class="sefar-email-header" style="padding:8px 32px 30px;">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:separate;background:{{ $theme['primary-soft'] }};border:1px solid {{ $theme['primary-soft'] }};border-radius:8px;">
            <tr><td align="center" style="padding:25px 20px 8px;">
                <p style="margin:0 0 8px;font-size:11px;letter-spacing:1px;font-weight:800;text-transform:uppercase;color:{{ $theme['muted'] }};">SU PRESUPUESTO PERSONALIZADO</p>
                <p style="margin:0 0 10px;font-size:32px;line-height:1.2;font-weight:800;color:{{ $theme['primary'] }};">{{ $totalLabel }}</p>
                <p style="margin:0;font-size:14px;line-height:1.65;">@if($paymentTerms['offer_minimum_applied'])Puede pagar el total o realizar un primer abono desde <strong>{{ $minimumLabel }}</strong> (mínimo inicial del 30 % de los honorarios).@elseif($paymentTerms['installment_allowed'])Puede pagar el total o realizar un abono mínimo del {{ $paymentTerms['initial_percent'] }} % (<strong>{{ $minimumLabel }}</strong>).@else Pago completo (100 %): <strong>{{ $totalLabel }}</strong>.@endif</p>
                @include('mail.partials.action',['url'=>$payUrl,'label'=>'Pagar ahora'])
                <p style="margin:0 0 16px;font-size:14px;font-weight:700;"><a href="{{ $url }}" style="color:{{ $theme['primary'] }};text-decoration:underline;">Ver mi presupuesto y responder</a></p>
            </td></tr>
        </table>
        <p style="margin:20px 0 0;font-size:13px;line-height:1.7;color:{{ $theme['muted'] }};">Su presupuesto personalizado está adjunto en PDF. Si necesita ayuda, contacte con Atención al Representado o responda a este correo.</p>
        <p style="margin:14px 0 0;font-size:12px;line-height:1.6;"><a href="{{ $url }}#responder" style="color:{{ $theme['muted'] }};">Indicar interés o hacer una consulta</a></p>
        @if(!empty($unsubscribeUrl))<p style="margin:20px 0 0;font-size:11px;line-height:1.5;"><a href="{{ $unsubscribeUrl }}" style="color:{{ $theme['muted'] }};text-decoration:underline;">Dejar de recibir estos correos</a></p>@endif
    </td></tr>
</table>
@if(!empty($trackingUrl))<img src="{{ $trackingUrl }}" alt="" width="1" height="1" style="display:block;width:1px;height:1px;border:0">@endif
@endcomponent
