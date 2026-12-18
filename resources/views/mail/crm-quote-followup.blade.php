@component('mail.layouts.base', ['title'=>'Su siguiente paso con Sefar Universal', 'badge'=>'SU PRESUPUESTO'])
    <p style="color:#a17f48;font-size:12px;font-weight:bold;letter-spacing:1px;">{{ $snapshot['number'] }}</p>
    <h1 style="font-size:25px;line-height:1.3;margin:10px 0 22px;">{{ $snapshot['service_name'] }}</h1>
    @foreach($blocks as $block)@if($block['type']==='capture'){{ $block['html'] }}@else<p style="margin:0 0 16px;">{{ $block['html'] }}</p>@endif @endforeach
    <p style="margin:26px 0;"><a class="sefar-email-action" href="{{ $url }}" style="display:inline-block;padding:14px 24px;background:#093143;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold;">Revisar mi presupuesto</a></p>
    <p><a href="{{ $payUrl }}" style="color:#093143;">Pagar ahora desde la app</a></p>
    <p style="font-size:13px;color:#536975;">Puede responder a este correo para conversar con nuestro equipo.</p>
    @if(!empty($unsubscribeUrl))<p style="margin:20px 0 0;font-size:11px;line-height:1.5;"><a href="{{ $unsubscribeUrl }}" style="color:#71838a;text-decoration:underline;">Dejar de recibir estos correos</a></p>@endif
@endcomponent
