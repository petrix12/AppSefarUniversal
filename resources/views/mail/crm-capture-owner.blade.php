@component('mail.layouts.base', ['title'=>'Tu representado ha completado un formulario', 'badge'=>'SEGUIMIENTO DEL REPRESENTADO'])
    <p>Hola {{ $ownerName }},</p>
    <h1 style="font-size:25px;line-height:1.35;margin:16px 0;">Tienes una nueva respuesta</h1>
    <p><strong>{{ $representedName }}</strong> completó el formulario <strong>{{ $formName }}</strong>.</p>
    <p style="font-size:13px;color:#657983;">Recibido el {{ $submittedAt }} · Hora de Caracas</p>
    <p>Revisa la respuesta en su ficha y acompaña al representado en su siguiente paso.</p>
    <p style="margin:26px 0;"><a class="sefar-email-action" href="{{ $responseUrl }}" style="display:inline-block;padding:14px 24px;background:#093143;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold;">Revisar respuesta en su ficha</a></p>
    <p style="font-size:13px;color:#657983;">También tienes este aviso en las notificaciones de la app.</p>
@endcomponent
