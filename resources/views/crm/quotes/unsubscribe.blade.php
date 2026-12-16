<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>Preferencias de correo · Sefar Universal</title><link rel="stylesheet" href="{{ asset('css/sefar.css') }}"><link rel="stylesheet" href="{{ asset('css/crm-quotes.css') }}"></head>
<body><main class="quote-shell"><section class="quote-response"><h1>Preferencias de correo</h1>
@if($done)<p>Hemos registrado su solicitud. No enviaremos más correos de presupuestos ni sus recordatorios a esta dirección.</p>
@else<p>Puede dejar de recibir correos de presupuestos y sus recordatorios en <strong>{{ $delivery->recipient_email }}</strong>.</p>
<form method="POST" action="{{ route('quotes.public.unsubscribe',$token) }}">@csrf<button class="quote-cta quote-button">Confirmar baja de estos correos</button></form>@endif
<p>Los comprobantes y otras comunicaciones necesarias sobre su cuenta pueden seguir enviándose.</p><p>info@sefaruniversal.com · +34 911 980 993</p></section></main></body></html>
